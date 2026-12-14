<?php


namespace Oembed\tests\embeds;

use UnitTester;

class VimeoTest extends EmbedTestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;


    public function testVimeoEmbedWithUrl()
    {
        // Test video URL
        $url = 'https://www.vimeo.com/76979871';

        $options = [
            'width' => 560,
            'height' => 315,
            'autoplay' => 1,
        ];

        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => true,
        ]);

        $adapter = $this->createEmbedAdapter('<iframe src="https://player.vimeo.com/video/76979871" width="400" height="300"></iframe>');

        $service->expects($this->once())
            ->method('createEmbed')
            ->with(
                $this->equalTo($url),
                $this->callback(function ($passedOptions) use ($options) {
                    return $passedOptions['autoplay'] === $options['autoplay'];
                }),
                $this->isType('array')
            )
            ->willReturn($adapter);

        $render = (string)$service->render($url, $options);

        // Assert that the render contains the iframe with DNT applied and dimensions overridden
        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('src="https://player.vimeo.com/video/76979871?', $render);
        $this->assertStringContainsString('dnt=1', $render);
        $this->assertStringContainsString('autoplay=1', $render);
        $this->assertStringContainsString('width="560"', $render);
        $this->assertStringContainsString('height="315"', $render);
    }

    /**
     * @dataProvider vimeoFallbackUrlProvider
     */
    public function testVimeoFallbackConvertsToPlayerUrl(string $inputUrl, string $expectedSrcPrefix)
    {
        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => false,
        ]);
        $service->method('createEmbed')->willReturn(null);

        $render = (string)$service->render($inputUrl);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString($expectedSrcPrefix, $render);
    }

    public static function vimeoFallbackUrlProvider(): array
    {
        return [
            'standard vimeo url' => ['https://vimeo.com/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'www vimeo url' => ['https://www.vimeo.com/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'unlisted privacy hash in path' => ['https://vimeo.com/76979871/abcdef1234', 'src="https://player.vimeo.com/video/76979871?h=abcdef1234'],
            'unlisted privacy hash in query' => ['https://vimeo.com/76979871?h=abcdef1234', 'src="https://player.vimeo.com/video/76979871?h=abcdef1234'],
            'channel video url' => ['https://vimeo.com/channels/staffpicks/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'group video url' => ['https://vimeo.com/groups/shortfilms/videos/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'album video url' => ['https://vimeo.com/album/12345/video/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'showcase video url' => ['https://vimeo.com/showcase/12345/video/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'manage video url' => ['https://vimeo.com/manage/videos/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'ondemand video url' => ['https://vimeo.com/ondemand/myfilm/76979871', 'src="https://player.vimeo.com/video/76979871?'],
            'already player url with h param' => ['https://player.vimeo.com/video/76979871?h=abc123', 'src="https://player.vimeo.com/video/76979871?h=abc123'],
        ];
    }

    public function testVimeoEmptyOembedDataFallsBackToPlayerUrlWithGdprAndOptions()
    {
        $url = 'https://vimeo.com/76979871';

        $service = $this->createServiceMock([
            'enableCache' => false,
            'enableGdpr' => true,
        ]);
        $service->method('createEmbed')->willReturn(new \wrav\oembed\adapters\EmbedAdapter([]));

        $render = (string)$service->render($url, [
            'autoplay' => 1,
            'width' => 640,
            'height' => 360,
        ]);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://player.vimeo.com/video/76979871', $render);
        $this->assertStringContainsString('dnt=1', $render);
        $this->assertStringContainsString('autoplay=1', $render);
        $this->assertStringContainsString('width="640"', $render);
        $this->assertStringContainsString('height="360"', $render);
    }

}
