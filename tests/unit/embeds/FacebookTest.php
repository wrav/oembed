<?php

namespace Oembed\tests\embeds;

use UnitTester;
use wrav\oembed\adapters\EmbedAdapter;

class FacebookTest extends EmbedTestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @dataProvider facebookFallbackUrlProvider
     */
    public function testFacebookFallbackConvertsToPluginEmbedUrl(string $inputUrl, string $expectedPluginPrefix)
    {
        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);
        $service->method('createEmbed')->willReturn(null);

        $render = (string)$service->render($inputUrl);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString($expectedPluginPrefix, $render);
        $this->assertStringContainsString(rawurlencode($inputUrl), $render);
    }

    public static function facebookFallbackUrlProvider(): array
    {
        return [
            'post url' => [
                'https://www.facebook.com/20531316728/posts/10154009990506729/',
                'https://www.facebook.com/plugins/post.php?href=',
            ],
            'permalink post url' => [
                'https://www.facebook.com/permalink.php?story_fbid=123&id=456',
                'https://www.facebook.com/plugins/post.php?href=',
            ],
            'photo url' => [
                'https://www.facebook.com/photo.php?fbid=123456',
                'https://www.facebook.com/plugins/post.php?href=',
            ],
            'photos url' => [
                'https://www.facebook.com/photos/123456',
                'https://www.facebook.com/plugins/post.php?href=',
            ],
            'video directory url' => [
                'https://www.facebook.com/facebook/videos/10153231379946729/',
                'https://www.facebook.com/plugins/video.php?href=',
            ],
            'video.php url' => [
                'https://www.facebook.com/video.php?v=10153231379946729',
                'https://www.facebook.com/plugins/video.php?href=',
            ],
            'watch url' => [
                'https://www.facebook.com/watch/?v=987654321',
                'https://www.facebook.com/plugins/video.php?href=',
            ],
            'reel url' => [
                'https://www.facebook.com/reel/1234567890',
                'https://www.facebook.com/plugins/video.php?href=',
            ],
            'fb.watch short url' => [
                'https://fb.watch/abc123def/',
                'https://www.facebook.com/plugins/video.php?href=',
            ],
            'page url' => [
                'https://www.facebook.com/facebook',
                'https://www.facebook.com/plugins/page.php?href=',
            ],
        ];
    }

    public function testFacebookAlreadyPluginUrlIsNotDoubleWrapped()
    {
        $pluginUrl = 'https://www.facebook.com/plugins/post.php?href=https%3A%2F%2Fwww.facebook.com%2Fuser%2Fposts%2F123';

        $service = $this->createServiceMock([
            'enableCache' => false,
        ]);
        $service->method('createEmbed')->willReturn(new EmbedAdapter([]));

        $render = (string)$service->render($pluginUrl);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertSame(1, substr_count($render, 'facebook.com/plugins/post.php'));
    }

    public function testCreateEmbedPassesFacebookTokenBeforeGet()
    {
        $requestedUrls = [];
        $oembedHtml = '<div class="fb-post" data-href="https://www.facebook.com/user/posts/123"></div>';

        $service = $this->createServiceWithHttpHandler(function ($request) use (&$requestedUrls, $oembedHtml) {
            $uri = (string)$request->getUri();
            $requestedUrls[] = $uri;

            if (str_contains($uri, 'graph.facebook.com') && str_contains($uri, 'oembed_post')) {
                return [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => json_encode([
                        'html' => $oembedHtml,
                        'provider_name' => 'Facebook',
                    ]),
                ];
            }

            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => 'https://www.facebook.com/user/posts/123',
                ],
                'body' => '<html><head><title>Facebook</title></head><body></body></html>',
            ];
        }, [
            'enableCache' => false,
            'facebookKey' => 'app123|secret456',
        ]);

        $render = (string)$service->render('https://www.facebook.com/user/posts/123');

        $this->assertStringContainsString('fb-post', $render);

        $graphRequests = array_values(array_filter(
            $requestedUrls,
            fn($u) => str_contains($u, 'graph.facebook.com') && str_contains($u, 'oembed_post')
        ));
        $this->assertCount(1, $graphRequests, 'Expected Facebook OEmbed endpoint to receive access token before Embed::get()');
        $this->assertStringContainsString('access_token=' . rawurlencode('app123|secret456'), $graphRequests[0]);
    }

    public function testCreateEmbedRespectsExplicitFacebookTokenOverride()
    {
        $requestedUrls = [];

        $service = $this->createServiceWithHttpHandler(function ($request) use (&$requestedUrls) {
            $uri = (string)$request->getUri();
            $requestedUrls[] = $uri;

            if (str_contains($uri, 'graph.facebook.com') && str_contains($uri, 'oembed_post')) {
                return [
                    'status' => 200,
                    'headers' => ['Content-Type' => 'application/json'],
                    'body' => json_encode([
                        'html' => '<div class="fb-post"></div>',
                    ]),
                ];
            }

            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => 'https://www.facebook.com/user/posts/123',
                ],
                'body' => '<html><head><title>Facebook</title></head><body></body></html>',
            ];
        }, [
            'enableCache' => false,
            'facebookKey' => 'default|token',
        ]);

        $render = (string)$service->render('https://www.facebook.com/user/posts/123', [
            'facebook:token' => 'override|token',
        ]);

        $this->assertStringContainsString('fb-post', $render);

        $graphRequests = array_values(array_filter(
            $requestedUrls,
            fn($u) => str_contains($u, 'graph.facebook.com') && str_contains($u, 'oembed_post')
        ));
        $this->assertCount(1, $graphRequests);
        $this->assertStringContainsString('access_token=' . rawurlencode('override|token'), $graphRequests[0]);
    }
}
