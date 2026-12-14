<?php

namespace Oembed\tests\embeds;

use UnitTester;
use wrav\oembed\extractors\detectors\GoogleMapsCode;
use wrav\oembed\extractors\detectors\OpenStreetMapCode;

class MapsTest extends EmbedTestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    public function testGoogleMapsExtractorWithoutApiKeyFromIssue151()
    {
        $url = 'https://www.google.com/maps/place/6210+Sursee/@47.1781402,8.0854718,14z/data=!3m1!4b1!4m6!3m5!1s0x47901ff0d464504f:0x579286997ff9b363!8m2!3d47.1714819!4d8.1111312!16zL20vMGcwdzJ3?entry=ttu';

        $service = $this->createServiceWithHttpHandler(function ($request) {
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => (string)$request->getUri(),
                ],
                'body' => '<html><head><title>6210 Sursee - Google Maps</title></head><body></body></html>',
            ];
        }, ['enableCache' => false]);

        $render = (string)$service->render($url);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://maps.google.com/maps?', $render);
        $this->assertStringContainsString('q=6210+Sursee', $render);
        $this->assertStringContainsString('z=14', $render);
        $this->assertStringContainsString('output=embed', $render);
        $this->assertStringContainsString('width="600"', $render);
        $this->assertStringContainsString('height="450"', $render);
        $this->assertStringNotContainsString('/maps/place/6210+Sursee', $render);
    }

    public function testGoogleMapsExtractorWithApiKeySetting()
    {
        $url = 'https://www.google.com/maps/place/6210+Sursee/@47.1781402,8.0854718,14z';

        $service = $this->createServiceWithHttpHandler(function ($request) {
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => (string)$request->getUri(),
                ],
                'body' => '<html><head><title>6210 Sursee - Google Maps</title></head><body></body></html>',
            ];
        }, [
            'enableCache' => false,
            'googleMapsKey' => 'test-gmaps-key',
        ]);

        $render = (string)$service->render($url);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://www.google.com/maps/embed/v1/place?', $render);
        $this->assertStringContainsString('key=test-gmaps-key', $render);
        $this->assertStringContainsString('q=6210+Sursee', $render);
        $this->assertStringContainsString('zoom=14', $render);
    }

    public function testGoogleMapsExtractorRespectsExplicitPerCallKeyOverride()
    {
        $url = 'https://www.google.com/maps/place/6210+Sursee/@47.1781402,8.0854718,14z';

        $service = $this->createServiceWithHttpHandler(function ($request) {
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => (string)$request->getUri(),
                ],
                'body' => '<html><head><title>Google Maps</title></head><body></body></html>',
            ];
        }, [
            'enableCache' => false,
            'googleMapsKey' => 'default-gmaps-key',
        ]);

        $render = (string)$service->render($url, [
            'google_maps:key' => 'override-gmaps-key',
        ]);

        $this->assertStringContainsString('key=override-gmaps-key', $render);
        $this->assertStringNotContainsString('default-gmaps-key', $render);
    }

    public function testGoogleMapsExtractorParsesEnvVarInGoogleMapsKey()
    {
        $envName = 'OEMBED_TEST_GMAPS_KEY';
        putenv($envName . '=env-gmaps-key');
        $_ENV[$envName] = 'env-gmaps-key';
        $_SERVER[$envName] = 'env-gmaps-key';

        try {
            $service = $this->createServiceWithHttpHandler(function ($request) {
                return [
                    'status' => 200,
                    'headers' => [
                        'Content-Type' => 'text/html',
                        'Content-Location' => (string)$request->getUri(),
                    ],
                    'body' => '<html><head><title>Google Maps</title></head><body></body></html>',
                ];
            }, [
                'enableCache' => false,
                'googleMapsKey' => '$' . $envName,
            ]);

            $render = (string)$service->render('https://www.google.com/maps/place/Zurich/@47.3769,8.5417,13z');

            $this->assertStringContainsString('https://www.google.com/maps/embed/v1/place?', $render);
            $this->assertStringContainsString('key=env-gmaps-key', $render);
        } finally {
            putenv($envName);
            unset($_ENV[$envName], $_SERVER[$envName]);
        }
    }

    public function testGoogleMapsShortLinkRedirectResolvesViaExtractor()
    {
        $service = $this->createServiceWithHttpHandler(function () {
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => 'https://www.google.com/maps/place/Zurich/@47.3769,8.5417,13z',
                ],
                'body' => '<html><head><title>Zurich - Google Maps</title></head><body></body></html>',
            ];
        }, ['enableCache' => false]);

        $render = (string)$service->render('https://maps.app.goo.gl/abc123');

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://maps.google.com/maps?', $render);
        $this->assertStringContainsString('q=Zurich', $render);
        $this->assertStringContainsString('z=13', $render);
        $this->assertStringContainsString('output=embed', $render);
    }

    /**
     * @dataProvider googleMapsUrlVariantsProvider
     */
    public function testGoogleMapsUrlVariantsWithAndWithoutKey(string $inputUrl, ?string $apiKey, array $expectedSubstrings)
    {
        $embedUrl = GoogleMapsCode::buildEmbedUrl($inputUrl, $apiKey);

        $this->assertNotNull($embedUrl);
        foreach ($expectedSubstrings as $expected) {
            $this->assertStringContainsString($expected, $embedUrl);
        }
    }

    public static function googleMapsUrlVariantsProvider(): array
    {
        return [
            'coordinate viewport keyless' => [
                'https://www.google.com/maps/@47.3769,8.5417,13z',
                null,
                ['https://maps.google.com/maps?', 'q=47.3769%2C8.5417', 'z=13', 'output=embed'],
            ],
            'coordinate viewport with key' => [
                'https://www.google.com/maps/@47.3769,8.5417,13z',
                'my-key',
                ['https://www.google.com/maps/embed/v1/view?', 'key=my-key', 'center=47.3769%2C8.5417', 'zoom=13'],
            ],
            'search url keyless' => [
                'https://www.google.com/maps/search/coffee+zurich/',
                null,
                ['https://maps.google.com/maps?', 'q=coffee+zurich', 'output=embed'],
            ],
            'search url with key' => [
                'https://www.google.com/maps/search/coffee+zurich/',
                'my-key',
                ['https://www.google.com/maps/embed/v1/search?', 'key=my-key', 'q=coffee+zurich'],
            ],
            'directions url keyless' => [
                'https://www.google.com/maps/dir/Bern/Lucerne/',
                null,
                ['https://maps.google.com/maps?', 'saddr=Bern', 'daddr=Lucerne', 'output=embed'],
            ],
            'directions url with key' => [
                'https://www.google.com/maps/dir/Bern/Lucerne/',
                'my-key',
                ['https://www.google.com/maps/embed/v1/directions?', 'key=my-key', 'origin=Bern', 'destination=Lucerne'],
            ],
            'regional google.ch domain' => [
                'https://www.google.ch/maps/place/Lucerne/',
                null,
                ['https://maps.google.com/maps?', 'q=Lucerne', 'output=embed'],
            ],
            'already embed url' => [
                'https://www.google.com/maps/embed?pb=!1m18!1m12',
                null,
                ['https://www.google.com/maps/embed?pb=!1m18!1m12'],
            ],
        ];
    }

    public function testNonMapsGoogleUrlIsNotConvertedToGoogleMapsIframe()
    {
        $url = 'https://www.google.com/search?q=craftcms';

        $this->assertNull(GoogleMapsCode::buildEmbedUrl($url));

        $service = $this->createServiceMock(['enableCache' => false]);
        $service->method('createEmbed')->willReturn(null);

        $render = (string)$service->render($url);
        $this->assertStringContainsString('src="https://www.google.com/search?q=craftcms"', $render);
        $this->assertStringNotContainsString('output=embed', $render);
    }

    public function testGoogleMapsNetworkExceptionFallsBackCleanly()
    {
        $url = 'https://www.google.com/maps/place/6210+Sursee/@47.1781402,8.0854718,14z';

        $service = $this->createServiceWithHttpHandler(function ($request) {
            throw new \Embed\Http\NetworkException('Connection timed out', 28, $request);
        }, ['enableCache' => false]);

        $render = (string)$service->render($url);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://maps.google.com/maps?', $render);
        $this->assertStringContainsString('output=embed', $render);
    }

    public function testOpenStreetMapExtractorFromIssue151PreservesFragment()
    {
        $url = 'https://www.openstreetmap.org/search?query=lucerne#map=12/47.0408/8.3172';

        $service = $this->createServiceWithHttpHandler(function () {
            // Simulate cURL Content-Location stripping the #fragment from the URL
            return [
                'status' => 200,
                'headers' => [
                    'Content-Type' => 'text/html',
                    'Content-Location' => 'https://www.openstreetmap.org/search?query=lucerne',
                ],
                'body' => '<html><head><title>OpenStreetMap</title></head><body></body></html>',
            ];
        }, ['enableCache' => false]);

        $render = (string)$service->render($url);

        $this->assertStringContainsString('<iframe', $render);
        $this->assertStringContainsString('https://www.openstreetmap.org/export/embed.html?', $render);
        $this->assertStringContainsString('bbox=', $render);
        $this->assertStringContainsString('layer=mapnik', $render);
        $this->assertStringContainsString('marker=47.04080%2C8.31720', $render);
        $this->assertStringContainsString('width="600"', $render);
        $this->assertStringContainsString('height="450"', $render);
    }

    public function testOpenStreetMapMlatMlonAndAlreadyEmbedAndFallback()
    {
        $mlatUrl = 'https://www.openstreetmap.org/?mlat=47.0408&mlon=8.3172#map=14/47.0408/8.3172';
        $embedUrl = OpenStreetMapCode::buildEmbedUrl($mlatUrl);
        $this->assertNotNull($embedUrl);
        $this->assertStringContainsString('https://www.openstreetmap.org/export/embed.html?', $embedUrl);
        $this->assertStringContainsString('marker=47.04080%2C8.31720', $embedUrl);

        $alreadyEmbed = 'https://www.openstreetmap.org/export/embed.html?bbox=8.25,47.00,8.38,47.08&layer=mapnik';
        $this->assertSame($alreadyEmbed, OpenStreetMapCode::buildEmbedUrl($alreadyEmbed));

        $service = $this->createServiceWithHttpHandler(function ($request) {
            throw new \Embed\Http\NetworkException('Connection timed out', 28, $request);
        }, ['enableCache' => false]);

        $render = (string)$service->render('https://www.openstreetmap.org/#map=12/47.0408/8.3172');
        $this->assertStringContainsString('https://www.openstreetmap.org/export/embed.html?', $render);
        $this->assertStringContainsString('marker=47.04080%2C8.31720', $render);
    }

    public function testOpenStreetMapRejectsNonCoordinateAndLookalikeUrls()
    {
        $this->assertNull(OpenStreetMapCode::buildEmbedUrl('https://www.openstreetmap.org/about'));
        $this->assertNull(OpenStreetMapCode::buildEmbedUrl('https://notopenstreetmap.org/#map=12/47.0/8.3'));
    }
}
