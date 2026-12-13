<?php


namespace Oembed\tests\embeds;

use UnitTester;

class YoutubeTest extends EmbedTestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;


    public function testYoutubeEmbedWithUrl()
    {
        // Test video URL
        $url = 'https://www.youtube.com/watch?v=9bZkp7q19f0';
        $options = [
            'width' => 560,
            'height' => 315,
            'autoplay' => 1,
            'loop' => 1,
        ];

        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => true,
        ]);

        $adapter = $this->createEmbedAdapter('<iframe src="https://www.youtube.com/embed/9bZkp7q19f0" width="480" height="270"></iframe>');

        $service->expects($this->once())
            ->method('createEmbed')
            ->with(
                $this->equalTo($url),
                $this->callback(function ($passedOptions) use ($options) {
                    return $passedOptions['width'] === $options['width']
                        && $passedOptions['height'] === $options['height']
                        && $passedOptions['autoplay'] === $options['autoplay']
                        && $passedOptions['loop'] === $options['loop'];
                }),
                $this->isType('array')
            )
            ->willReturn($adapter);

        $render = (string)$service->render($url, $options);

        // Assert that the render contains the iframe parts with GDPR-safe domain and playlist parameter
        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('src="https://www.youtube-nocookie.com/embed/9bZkp7q19f0', $render);
        $this->assertStringContainsString('width="560"', $render);
        $this->assertStringContainsString('height="315"', $render);
        $this->assertStringContainsString('autoplay=1', $render);
        $this->assertStringContainsString('loop=1', $render);
        $this->assertStringContainsString('playlist=9bZkp7q19f0', $render);
    }

    /**
     * Reproduces issue #180: when createEmbed fails on staging/live, /watch URLs must fall back
     * to /embed/{id} rather than rendering an unembeddable youtube.com/watch iframe.
     */
    public function testYoutubeWatchUrlFallbackConvertsToEmbedUrl()
    {
        $url = 'https://www.youtube.com/watch?v=_HWRGKfSq3A';
        $options = [
            'params' => [
                'enablejsapi' => 1,
            ],
        ];

        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => false,
        ]);
        $service->expects($this->once())
            ->method('createEmbed')
            ->willReturn(null);

        $render = (string)$service->render($url, $options);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('src="https://www.youtube.com/embed/_HWRGKfSq3A?enablejsapi=1', $render);
        $this->assertStringNotContainsString('youtube.com/watch', $render);
        $this->assertStringContainsString('allowfullscreen', $render);

        // Verify GDPR and YouTube looping also work on fallback /watch URLs
        $gdprService = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => true,
        ]);
        $gdprService->expects($this->once())
            ->method('createEmbed')
            ->willReturn(null);

        $gdprRender = (string)$gdprService->render($url, [
            'params' => ['enablejsapi' => 1],
            'loop' => 1,
        ]);

        $this->assertStringContainsString('src="https://www.youtube-nocookie.com/embed/_HWRGKfSq3A?', $gdprRender);
        $this->assertStringContainsString('playlist=_HWRGKfSq3A', $gdprRender);
        $this->assertStringContainsString('loop=1', $gdprRender);
        $this->assertStringContainsString('enablejsapi=1', $gdprRender);
    }

    /**
     * When EmbedAdapter is returned with empty oEmbed data, /watch URLs must still convert to /embed/{id}.
     */
    public function testYoutubeEmptyOembedDataFallsBackToEmbedUrl()
    {
        $url = 'https://www.youtube.com/watch?v=_HWRGKfSq3A';
        $options = [
            'params' => [
                'enablejsapi' => 1,
            ],
        ];

        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => false,
        ]);
        $service->expects($this->once())
            ->method('createEmbed')
            ->willReturn(new \wrav\oembed\adapters\EmbedAdapter([]));

        $render = (string)$service->render($url, $options);

        $this->assertStringContainsString('src="https://www.youtube.com/embed/_HWRGKfSq3A?enablejsapi=1', $render);
        $this->assertStringNotContainsString('youtube.com/watch', $render);
    }

    /**
     * @dataProvider youtubeUrlFormatsProvider
     */
    public function testYoutubeUrlFormatsFallbackToEmbedUrl(string $url, string $expectedSrcFragment)
    {
        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => false,
        ]);
        $service->expects($this->once())
            ->method('createEmbed')
            ->willReturn(null);

        $render = (string)$service->render($url);

        $this->assertStringContainsString($expectedSrcFragment, $render);
        $this->assertStringNotContainsString('youtube.com/watch', $render);
    }

    public static function youtubeUrlFormatsProvider(): array
    {
        return [
            'www watch url' => [
                'https://www.youtube.com/watch?v=_HWRGKfSq3A',
                'src="https://www.youtube.com/embed/_HWRGKfSq3A?',
            ],
            'bare youtube.com watch url' => [
                'https://youtube.com/watch?v=_HWRGKfSq3A',
                'src="https://www.youtube.com/embed/_HWRGKfSq3A?',
            ],
            'mobile m.youtube.com watch url' => [
                'https://m.youtube.com/watch?v=_HWRGKfSq3A',
                'src="https://www.youtube.com/embed/_HWRGKfSq3A?',
            ],
            'youtu.be short url' => [
                'https://youtu.be/_HWRGKfSq3A',
                'src="https://www.youtube.com/embed/_HWRGKfSq3A?',
            ],
            'shorts url' => [
                'https://www.youtube.com/shorts/9bZkp7q19f0',
                'src="https://www.youtube.com/embed/9bZkp7q19f0?',
            ],
            'live url' => [
                'https://www.youtube.com/live/9bZkp7q19f0',
                'src="https://www.youtube.com/embed/9bZkp7q19f0?',
            ],
            'watch url with timestamp' => [
                'https://www.youtube.com/watch?v=_HWRGKfSq3A&t=1m30s',
                'src="https://www.youtube.com/embed/_HWRGKfSq3A?start=90',
            ],
            'watch url with playlist' => [
                'https://www.youtube.com/watch?v=_HWRGKfSq3A&list=PL12345',
                'src="https://www.youtube.com/embed/_HWRGKfSq3A?list=PL12345',
            ],
        ];
    }

}
