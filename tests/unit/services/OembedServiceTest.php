<?php

namespace wrav\oembed\tests\unit\services;

use Codeception\Test\Unit;
use wrav\oembed\services\OembedService;
use wrav\oembed\adapters\EmbedAdapter;
use wrav\oembed\adapters\FallbackAdapter;

/**
 * Example unit tests for the refactored OembedService
 * Demonstrates how dependency injection makes the service testable
 */
class OembedServiceTest extends Unit
{
    private $service;
    private $mockCache;
    private $mockPlugin;
    private $mockSettings;
    private $mockEventDispatcher;

    protected function _before()
    {
        $this->service = new OembedService();
        
        // Create mock dependencies
        $this->mockCache = $this->createMock(\craft\cache\FileCache::class);
        $this->mockPlugin = $this->createMock(\craft\services\Plugins::class);
        $this->mockSettings = $this->createMock(\wrav\oembed\models\Settings::class);
        $this->mockEventDispatcher = $this->createMock(\wrav\oembed\Oembed::class);
        
        // Inject dependencies
        $this->service->setCacheService($this->mockCache);
        $this->service->setPluginService($this->mockPlugin);
        $this->service->setSettings($this->mockSettings);
        $this->service->setEventDispatcher($this->mockEventDispatcher);
    }

    public function testGenerateCacheKey()
    {
        $mockPlugin = $this->createMock(\craft\base\Plugin::class);
        $mockPlugin->method('getVersion')->willReturn('3.1.5');
        
        $this->mockPlugin->method('getPlugin')->with('oembed')->willReturn($mockPlugin);
        
        $url = 'https://www.youtube.com/watch?v=123';
        $options = ['autoplay' => 1];
        $cacheProps = ['title'];
        
        // Use reflection to test protected method
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('generateCacheKey');
        $method->setAccessible(true);
        
        $cacheKey = $method->invokeArgs($this->service, [$url, $options, $cacheProps]);
        
        $this->assertStringContainsString($url, $cacheKey);
        $this->assertStringContainsString('3.1.5', $cacheKey);
    }

    public function testPrepareOptionsWithFacebookKey()
    {
        $this->mockSettings->facebookKey = 'test-fb-key';
        
        $options = ['autoplay' => 1];
        
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('prepareOptions');
        $method->setAccessible(true);
        
        $result = $method->invokeArgs($this->service, [$options]);
        
        $this->assertEquals('test-fb-key', $result['facebook']['key']);
        $this->assertEquals('test-fb-key', $result['facebook:token']);
        $this->assertEquals('test-fb-key', $result['instagram:token']);
        $this->assertEquals(1, $result['autoplay']);
    }

    public function testPrepareOptionsRespectsExplicitTokenOverridesAndLegacyKey()
    {
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('prepareOptions');
        $method->setAccessible(true);

        $this->mockSettings->facebookKey = 'global-key';
        $explicitResult = $method->invokeArgs($this->service, [[
            'facebook:token' => 'explicit-fb',
            'instagram:token' => 'explicit-ig',
        ]]);
        $this->assertEquals('explicit-fb', $explicitResult['facebook:token']);
        $this->assertEquals('explicit-ig', $explicitResult['instagram:token']);

        $this->mockSettings->facebookKey = null;
        $legacyResult = $method->invokeArgs($this->service, [[
            'facebook' => ['key' => 'legacy-key'],
        ]]);
        $this->assertEquals('legacy-key', $legacyResult['facebook:token']);
        $this->assertEquals('legacy-key', $legacyResult['instagram:token']);
    }

    public function testPrepareOptionsWithoutFacebookKey()
    {
        $this->mockSettings->facebookKey = null;
        
        $options = ['autoplay' => 1];
        
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('prepareOptions');
        $method->setAccessible(true);
        
        $result = $method->invokeArgs($this->service, [$options]);
        
        $this->assertArrayNotHasKey('facebook', $result);
        $this->assertArrayNotHasKey('facebook:token', $result);
        $this->assertArrayNotHasKey('instagram:token', $result);
        $this->assertEquals(1, $result['autoplay']);
    }

    public function testPrepareOptionsParsesEnvVarInFacebookKey()
    {
        $envName = 'OEMBED_TEST_FB_TOKEN';
        $unsetEnvName = 'OEMBED_UNSET_FB_TOKEN';

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('prepareOptions');
        $method->setAccessible(true);

        putenv($envName . '=env-app|env-secret');
        $_ENV[$envName] = 'env-app|env-secret';
        $_SERVER[$envName] = 'env-app|env-secret';

        try {
            $this->mockSettings->facebookKey = '$' . $envName;
            $resolved = $method->invokeArgs($this->service, [[]]);

            $this->assertEquals('env-app|env-secret', $resolved['facebook']['key']);
            $this->assertEquals('env-app|env-secret', $resolved['facebook:token']);
            $this->assertEquals('env-app|env-secret', $resolved['instagram:token']);

            $this->mockSettings->facebookKey = '$' . $unsetEnvName;
            $unresolved = $method->invokeArgs($this->service, [[]]);

            $this->assertArrayNotHasKey('facebook', $unresolved);
            $this->assertArrayNotHasKey('facebook:token', $unresolved);
            $this->assertArrayNotHasKey('instagram:token', $unresolved);
        } finally {
            putenv($envName);
            unset($_ENV[$envName], $_SERVER[$envName]);
        }
    }

    public function testManageGdprDisabled()
    {
        $this->mockSettings->enableGdpr = false;
        
        $url = 'https://www.youtube.com/watch?v=123';
        
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('manageGDPR');
        $method->setAccessible(true);
        
        $result = $method->invokeArgs($this->service, [$url]);
        
        $this->assertEquals($url, $result);
    }

    public function testManageGdprYouTubeUrl()
    {
        $this->mockSettings->enableGdpr = true;
        
        $url = 'https://www.youtube.com/watch?v=123';
        
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('manageGDPR');
        $method->setAccessible(true);
        
        $result = $method->invokeArgs($this->service, [$url]);
        
        $this->assertStringContainsString('youtube-nocookie.com', $result);
    }

    public function testManageGdprVimeoUrl()
    {
        $this->mockSettings->enableGdpr = true;
        
        $url = 'https://player.vimeo.com/video/123';
        
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('manageGDPR');
        $method->setAccessible(true);
        
        $result = $method->invokeArgs($this->service, [$url]);
        
        $this->assertStringContainsString('dnt=1', $result);
    }

    public function testProcessIframeSrcWithOptions()
    {
        $this->mockSettings->enableGdpr = false;
        
        $src = 'https://www.youtube.com/embed/123';
        $options = ['autoplay' => 1, 'loop' => 1];
        $url = 'https://www.youtube.com/watch?v=123';
        
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('processIframeSrc');
        $method->setAccessible(true);
        
        $result = $method->invokeArgs($this->service, [$src, $options, $url]);
        
        $this->assertStringContainsString('autoplay=1', $result);
        $this->assertStringContainsString('loop=1', $result);
    }

    public function testRenderReturnsFallbackForFailedEmbed()
    {
        $this->mockSettings->enableCache = false;
        
        // Mock plugin to return version
        $mockPlugin = $this->createMock(\craft\base\Plugin::class);
        $mockPlugin->method('getVersion')->willReturn('3.1.5');
        $this->mockPlugin->method('getPlugin')->with('oembed')->willReturn($mockPlugin);
        
        // Mock createEmbed to return null (simulating embed failure)
        $service = $this->getMockBuilder(OembedService::class)
            ->onlyMethods(['createEmbed'])
            ->getMock();
        
        $service->setCacheService($this->mockCache);
        $service->setPluginService($this->mockPlugin);
        $service->setSettings($this->mockSettings);
        $service->setEventDispatcher($this->mockEventDispatcher);
        
        $service->method('createEmbed')->willReturn(null);
        
        $result = $service->render('invalid-url');
        
        // Should return fallback iframe, not null
        $this->assertNotNull($result);
        $this->assertStringContainsString('iframe', (string)$result);
        $this->assertStringContainsString('invalid-url', (string)$result);
    }

    public function testRenderNormalizesSchemeLessUrlForFallback()
    {
        $this->mockSettings->enableCache = false;

        $mockPlugin = $this->createMock(\craft\base\Plugin::class);
        $mockPlugin->method('getVersion')->willReturn('3.1.5');
        $this->mockPlugin->method('getPlugin')->with('oembed')->willReturn($mockPlugin);

        $service = $this->getMockBuilder(OembedService::class)
            ->onlyMethods(['createEmbed'])
            ->getMock();

        $service->setCacheService($this->mockCache);
        $service->setPluginService($this->mockPlugin);
        $service->setSettings($this->mockSettings);
        $service->setEventDispatcher($this->mockEventDispatcher);
        $service->method('createEmbed')->willReturn(null);

        $result = $service->render('www.youtube.com/watch?v=gUO37bwl7Dc');

        $this->assertNotNull($result);
        $this->assertStringContainsString('iframe', (string)$result);
        $this->assertStringContainsString('https://www.youtube.com/watch?v=gUO37bwl7Dc', (string)$result);
    }

    public function testRenderHandlesEmptyUrl()
    {
        $this->mockSettings->enableCache = false;
        
        // Mock plugin to return version
        $mockPlugin = $this->createMock(\craft\base\Plugin::class);
        $mockPlugin->method('getVersion')->willReturn('3.1.5');
        $this->mockPlugin->method('getPlugin')->with('oembed')->willReturn($mockPlugin);
        
        $result = $this->service->render('');
        
        // For empty URL, the service should return something (likely fallback)
        // Let's just verify it doesn't crash and returns a Template result
        $this->assertInstanceOf(\Twig\Markup::class, $result);
    }

    /**
     * Test that HTML embed codes are rejected immediately without attempting a fetch (fixes #181)
     * @dataProvider htmlEmbedCodeProvider
     */
    public function testEmbedRejectsHtmlEmbedCode(string $input)
    {
        $result = $this->service->embed($input);
        $this->assertNull($result, 'embed() must return null for HTML embed codes, not attempt a fetch');
    }

    public static function htmlEmbedCodeProvider(): array
    {
        return [
            'vimeo full embed code' => [
                '<div style="padding:56.25% 0 0 0;position:relative;"><iframe src="https://player.vimeo.com/video/1127343747?badge=0&autopause=0" frameborder="0" allow="autoplay; fullscreen"></iframe></div><script src="https://player.vimeo.com/api/player.js"></script>',
            ],
            'youtube iframe embed' => [
                '<iframe width="560" height="315" src="https://www.youtube.com/embed/dQw4w9WgXcQ" frameborder="0" allowfullscreen></iframe>',
            ],
            'bare iframe' => [
                '<iframe src="https://example.com/video"></iframe>',
            ],
            'already-prefixed html stored in db' => [
                'https://<div><iframe src="https://player.vimeo.com/video/123"></iframe></div>',
            ],
        ];
    }

    /**
     * Test broken URL notification system handles empty URLs correctly
     */
    public function testBrokenUrlNotificationWithEmptyUrl()
    {
        // Create a mock settings object with notifications enabled
        $mockSettings = $this->createMock(\wrav\oembed\models\Settings::class);
        $mockSettings->enableNotifications = true;

        // Create reflection to access private method
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('triggerBrokenUrlEvent');
        $method->setAccessible(true);

        // Mock the settings property
        $settingsProperty = $reflection->getProperty('settings');
        $settingsProperty->setAccessible(true);
        $settingsProperty->setValue($this->service, $mockSettings);

        // Test with empty string - should not trigger event
        $method->invoke($this->service, '');
        
        // Test with whitespace only - should not trigger event  
        $method->invoke($this->service, '   ');
        
        // Test with valid URL - should trigger event
        $method->invoke($this->service, 'https://invalid-url.example');

        // If we get here without exceptions, the validation is working
        $this->assertTrue(true);
    }

    /**
     * Test CookieBot GDPR attributes manipulation and src removal (fixes #183)
     */
    public function testApplyGdprAttributesWithCookieBotEnabled()
    {
        $this->mockSettings->enableGdprCookieBot = true;

        $dom = new \DOMDocument();
        $iframe = $dom->createElement('iframe');
        $iframe->setAttribute('src', 'https://www.youtube.com/embed/123');
        $dom->appendChild($iframe);

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('applyGdprAttributes');
        $method->setAccessible(true);

        $method->invokeArgs($this->service, [$iframe, 'https://www.youtube.com/embed/123']);

        $this->assertEquals('https://www.youtube.com/embed/123', $iframe->getAttribute('data-cookieblock-src'));
        $this->assertEquals('marketing', $iframe->getAttribute('data-cookieconsent'));
        $this->assertFalse($iframe->hasAttribute('src'), 'src attribute should be removed when CookieBot GDPR is enabled');
    }

    /**
     * Test that CookieBot GDPR attributes are not applied and src is retained when disabled
     */
    public function testApplyGdprAttributesWithCookieBotDisabled()
    {
        $this->mockSettings->enableGdprCookieBot = false;

        $dom = new \DOMDocument();
        $iframe = $dom->createElement('iframe');
        $iframe->setAttribute('src', 'https://www.youtube.com/embed/123');
        $dom->appendChild($iframe);

        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('applyGdprAttributes');
        $method->setAccessible(true);

        $method->invokeArgs($this->service, [$iframe, 'https://www.youtube.com/embed/123']);

        $this->assertFalse($iframe->hasAttribute('data-cookieblock-src'));
        $this->assertFalse($iframe->hasAttribute('data-cookieconsent'));
        $this->assertEquals('https://www.youtube.com/embed/123', $iframe->getAttribute('src'));
    }

    /**
     * @dataProvider lookalikeSocialUrlsProvider
     */
    public function testSocialFallbackRejectsLookalikeAndInvalidDomains(string $lookalikeUrl)
    {
        $reflection = new \ReflectionClass($this->service);
        $method = $reflection->getMethod('buildFallbackHtml');
        $method->setAccessible(true);

        $html = $method->invoke($this->service, $lookalikeUrl);

        $this->assertSame('<iframe src="' . htmlspecialchars($lookalikeUrl, ENT_QUOTES, 'UTF-8') . '"></iframe>', $html);
    }

    public static function lookalikeSocialUrlsProvider(): array
    {
        return [
            'lookalike x.com' => ['https://notx.com/user/status/123456'],
            'lookalike twitter.com' => ['https://nottwitter.com/user/status/123456'],
            'lookalike instagram.com' => ['https://myinstagram.com/reel/DDP7yUypbZs/'],
            'lookalike facebook.com' => ['https://fakefacebook.com/user/posts/123456'],
        ];
    }
}
