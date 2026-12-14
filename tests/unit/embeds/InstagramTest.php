<?php


namespace Oembed\tests\embeds;

use UnitTester;

class InstagramTest extends EmbedTestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;


    public function testInstagramEmbedWithUrl()
    {
        // Test post URL
        $url = 'https://www.instagram.com/reel/DDP7yUypbZs/';
        $options = [
            'params' => [
                'hidecaption' => true,
            ],
        ];

        $service = $this->createServiceMock([
            'enableCache' => false,
            'facebookKey' => 'abc123|secret',
        ]);

        $adapter = $this->createEmbedAdapter('<iframe src="https://www.instagram.com/reel/DDP7yUypbZs/embed" width="400" height="300"></iframe>');

        $service->expects($this->once())
            ->method('createEmbed')
            ->with(
                $this->equalTo($url),
                $this->callback(function ($passedOptions) use ($options) {
                    return isset($passedOptions['facebook']['key'])
                        && $passedOptions['facebook']['key'] === 'abc123|secret'
                        && isset($passedOptions['facebook:token'])
                        && $passedOptions['facebook:token'] === 'abc123|secret'
                        && isset($passedOptions['instagram:token'])
                        && $passedOptions['instagram:token'] === 'abc123|secret'
                        && isset($passedOptions['params']['hidecaption'])
                        && $passedOptions['params']['hidecaption'] === $options['params']['hidecaption'];
                }),
                $this->isType('array')
            )
            ->willReturn($adapter);

        $render = (string)$service->render($url, $options);

        // Assert that the render contains the iframe parts and preserves parameters
        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('instagram.com/reel/DDP7yUypbZs', $render);
        $this->assertStringContainsString('hidecaption=1', $render);
    }

    /**
     * @dataProvider instagramFallbackUrlProvider
     */
    public function testInstagramFallbackConvertsToEmbedUrl(string $inputUrl, string $expectedEmbedPath, bool $emptyErrorAdapter)
    {
        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);

        if ($emptyErrorAdapter) {
            $service->method('createEmbed')->willReturn(new \wrav\oembed\adapters\EmbedAdapter([
                'error' => ['message' => 'Invalid OAuth access token'],
            ]));
        } else {
            $service->method('createEmbed')->willReturn(null);
        }

        $render = (string)$service->render($inputUrl);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://www.instagram.com/' . $expectedEmbedPath, $render);
    }

    public static function instagramFallbackUrlProvider(): array
    {
        return [
            'reel url with createEmbed failure' => ['https://www.instagram.com/reel/DDP7yUypbZs/', 'reel/DDP7yUypbZs/embed/', false],
            'reel url with error json response' => ['https://www.instagram.com/reel/DDP7yUypbZs/', 'reel/DDP7yUypbZs/embed/', true],
            'reels url' => ['https://www.instagram.com/reels/DDP7yUypbZs/', 'reel/DDP7yUypbZs/embed/', false],
            'post url' => ['https://www.instagram.com/p/C1234567890/', 'p/C1234567890/embed/', false],
            'tv url' => ['https://www.instagram.com/tv/C1234567890/', 'tv/C1234567890/embed/', false],
            'user prefixed post url' => ['https://www.instagram.com/some.user/p/C1234567890/', 'p/C1234567890/embed/', false],
            'short instagr.am url' => ['https://instagr.am/p/C1234567890/', 'p/C1234567890/embed/', false],
            'already embed url' => ['https://www.instagram.com/reel/DDP7yUypbZs/embed/', 'reel/DDP7yUypbZs/embed/', false],
        ];
    }

    public function testCreateEmbedPassesInstagramTokenBeforeGet()
    {
        $requestedUrls = [];
        $oembedHtml = '<blockquote class="instagram-media" data-instgrm-permalink="https://www.instagram.com/reel/DDP7yUypbZs/"></blockquote>';

        $service = $this->createServiceWithHttpHandler(function ($request) use (&$requestedUrls, $oembedHtml) {
            $uri = (string)$request->getUri();
            $requestedUrls[] = $uri;

            if (str_contains($uri, 'graph.facebook.com') && str_contains($uri, 'instagram_oembed')) {
                return [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => json_encode([
                        'html' => $oembedHtml,
                        'provider_name' => 'Instagram',
                    ]),
                ];
            }

            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => 'https://www.instagram.com/reel/DDP7yUypbZs/',
                ],
                'body' => '<html><head><title>Instagram</title></head><body></body></html>',
            ];
        }, [
            'enableCache' => false,
            'facebookKey' => 'app123|secret456',
        ]);

        $render = (string)$service->render('https://www.instagram.com/reel/DDP7yUypbZs/');

        $this->assertStringContainsString('instagram-media', $render);
        $this->assertStringNotContainsString('<iframe', $render);

        $graphRequests = array_values(array_filter(
            $requestedUrls,
            fn($u) => str_contains($u, 'graph.facebook.com') && str_contains($u, 'instagram_oembed')
        ));
        $this->assertCount(1, $graphRequests, 'Expected Instagram OEmbed endpoint to receive access token before Embed::get()');
        $this->assertStringContainsString('access_token=' . rawurlencode('app123|secret456'), $graphRequests[0]);
    }

}
