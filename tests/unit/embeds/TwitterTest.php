<?php


namespace Oembed\tests\embeds;

use UnitTester;

class TwitterTest extends EmbedTestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;


    public function testXDotComEmbedWithUrl()
    {
        // Test video URL
        $url = 'https://x.com/pathfinderSport/status/1234567890?mx=2';

        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);

        $adapter = $this->createEmbedAdapter('<blockquote class="twitter-tweet"><p>Some tweet</p><a href="https://twitter.com/pathfinderSport/status/1234567890">link</a></blockquote>');

        $service->expects($this->once())
            ->method('createEmbed')
            ->with(
                $this->equalTo($url),
                $this->isType('array'),
                $this->isType('array')
            )
            ->willReturn($adapter);

        $render = (string)$service->render($url);

        // Assert that the render contains the blockquote twitter embed
        $this->assertStringContainsString('<blockquote class="twitter-tweet"', $render);
        $this->assertStringContainsString('https://twitter.com/pathfinderSport/status/1234567890', $render);
    }

    public function testXDotComFallbackRendersTwitterBlockquoteNotIframe()
    {
        $url = 'https://x.com/pathfinderSport/status/1234567890?mx=2';

        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);
        $service->method('createEmbed')->willReturn(null);

        $render = (string)$service->render($url);

        $this->assertStringContainsString('<blockquote class="twitter-tweet"', $render);
        $this->assertStringContainsString('https://twitter.com/pathfinderSport/status/1234567890', $render);
        $this->assertStringContainsString('platform.twitter.com/widgets.js', $render);
        $this->assertStringNotContainsString('<iframe', $render);
    }

    public function testXDotComEmptyOembedDataFallsBackToTwitterBlockquote()
    {
        $url = 'https://x.com/CraftCMS/status/1841885051660829140';

        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);
        $service->method('createEmbed')->willReturn(new \wrav\oembed\adapters\EmbedAdapter([]));

        $render = (string)$service->render($url);

        $this->assertStringContainsString('<blockquote class="twitter-tweet"', $render);
        $this->assertStringContainsString('https://twitter.com/CraftCMS/status/1841885051660829140', $render);
        $this->assertStringContainsString('platform.twitter.com/widgets.js', $render);
        $this->assertStringNotContainsString('<iframe', $render);
    }

    /**
     * @dataProvider twitterUrlVariantsProvider
     */
    public function testTwitterAndXUrlVariantsFallbackToBlockquote(string $inputUrl, string $expectedTweetUrl)
    {
        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);
        $service->method('createEmbed')->willReturn(null);

        $render = (string)$service->render($inputUrl);

        $this->assertStringContainsString('<blockquote class="twitter-tweet"', $render);
        $this->assertStringContainsString($expectedTweetUrl, $render);
        $this->assertStringNotContainsString('<iframe', $render);
    }

    public static function twitterUrlVariantsProvider(): array
    {
        return [
            'x.com status' => ['https://x.com/jack/status/20', 'https://twitter.com/jack/status/20'],
            'www.x.com status' => ['https://www.x.com/jack/status/20', 'https://twitter.com/jack/status/20'],
            'mobile.x.com status' => ['https://mobile.x.com/jack/status/20', 'https://twitter.com/jack/status/20'],
            'twitter.com status' => ['https://twitter.com/jack/status/20', 'https://twitter.com/jack/status/20'],
            'mobile.twitter.com status' => ['https://mobile.twitter.com/jack/status/20', 'https://twitter.com/jack/status/20'],
            'x.com i/web/status' => ['https://x.com/i/web/status/1234567890', 'https://twitter.com/i/status/1234567890'],
            'x.com status with query params' => ['https://x.com/jack/status/20?mx=2&s=20', 'https://twitter.com/jack/status/20'],
        ];
    }

    public function testCreateEmbedFallsBackToPublishTwitterOembedOnLoginRedirect()
    {
        $requestedUrls = [];
        $oembedHtml = '<blockquote class="twitter-tweet"><p>Hello X</p><a href="https://x.com/jack/status/20">March 21, 2006</a></blockquote>';

        $service = $this->createServiceWithHttpHandler(function ($request) use (&$requestedUrls, $oembedHtml) {
            $uri = (string)$request->getUri();
            $requestedUrls[] = $uri;

            if (str_contains($uri, 'publish.twitter.com/oembed')) {
                return [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => json_encode([
                        'url' => 'https://x.com/jack/status/20',
                        'author_name' => 'jack',
                        'html' => $oembedHtml,
                        'provider_name' => 'Twitter',
                    ]),
                ];
            }

            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => 'https://x.com/i/flow/login?redirect_after_login=%2Fjack%2Fstatus%2F20',
                ],
                'body' => '<html><head><title>X / Log in</title></head><body></body></html>',
            ];
        }, ['enableCache' => false]);

        $render = (string)$service->render('https://x.com/jack/status/20?mx=2');

        $this->assertStringContainsString('<blockquote class="twitter-tweet"', $render);
        $this->assertStringContainsString('Hello X', $render);
        $this->assertStringNotContainsString('<iframe', $render);
        $this->assertNotEmpty(array_filter($requestedUrls, fn($u) => str_contains($u, 'publish.twitter.com/oembed')));
    }

    public function testCreateEmbedFallsBackToPublishTwitterOembedOnNetworkException()
    {
        $requestedUrls = [];
        $oembedHtml = '<blockquote class="twitter-tweet"><p>Recovered via API</p><a href="https://x.com/jack/status/20">March 21, 2006</a></blockquote>';

        $service = $this->createServiceWithHttpHandler(function ($request) use (&$requestedUrls, $oembedHtml) {
            $uri = (string)$request->getUri();
            $requestedUrls[] = $uri;

            if (str_contains($uri, 'publish.twitter.com/oembed')) {
                return [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => json_encode([
                        'url' => 'https://x.com/jack/status/20',
                        'html' => $oembedHtml,
                    ]),
                ];
            }

            throw new \Embed\Http\NetworkException('Blocked or timed out', 28, $request);
        }, ['enableCache' => false]);

        $render = (string)$service->render('https://x.com/jack/status/20');

        $this->assertStringContainsString('<blockquote class="twitter-tweet"', $render);
        $this->assertStringContainsString('Recovered via API', $render);
        $this->assertStringNotContainsString('<iframe', $render);
        $this->assertNotEmpty(array_filter($requestedUrls, fn($u) => str_contains($u, 'publish.twitter.com/oembed')));
    }

}
