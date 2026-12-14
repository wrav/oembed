<?php

namespace Oembed\tests\embeds;

use craft\test\TestCase;
use wrav\oembed\adapters\EmbedAdapter;
use wrav\oembed\models\Settings;
use wrav\oembed\services\OembedService;

abstract class EmbedTestCase extends TestCase
{
    protected function createServiceMock(array $settingsOverrides = []): OembedService
    {
        $service = $this->getMockBuilder(OembedService::class)
            ->onlyMethods(['createEmbed'])
            ->getMock();

        $cache = $this->createMock(\craft\cache\FileCache::class);
        $service->setCacheService($cache);

        $plugin = $this->createMock(\craft\base\Plugin::class);
        $plugin->method('getVersion')->willReturn('test-version');

        $pluginService = $this->createMock(\craft\services\Plugins::class);
        $pluginService->method('getPlugin')->with('oembed')->willReturn($plugin);
        $service->setPluginService($pluginService);

        $settings = new Settings();
        foreach ($settingsOverrides as $key => $value) {
            $settings->$key = $value;
        }
        $service->setSettings($settings);

        $service->setEventDispatcher($this->createMock(\wrav\oembed\Oembed::class));

        return $service;
    }

    /**
     * Create an OembedService instance whose Crawler delegates HTTP requests to a deterministic handler.
     */
    protected function createServiceWithHttpHandler(callable $handler, array $settingsOverrides = []): OembedService
    {
        $responseFactory = \Embed\Http\FactoryDiscovery::getResponseFactory();
        $streamFactory = \Embed\Http\FactoryDiscovery::getStreamFactory();

        $client = new class ($handler, $responseFactory, $streamFactory) implements \Psr\Http\Client\ClientInterface {
            private $handler;
            private $responseFactory;
            private $streamFactory;

            public function __construct(callable $handler, $responseFactory, $streamFactory)
            {
                $this->handler = $handler;
                $this->responseFactory = $responseFactory;
                $this->streamFactory = $streamFactory;
            }

            public function sendRequest(\Psr\Http\Message\RequestInterface $request): \Psr\Http\Message\ResponseInterface
            {
                $result = ($this->handler)($request, $this->responseFactory, $this->streamFactory);
                if ($result instanceof \Psr\Http\Message\ResponseInterface) {
                    return $result;
                }

                $status = $result['status'] ?? 200;
                $headers = $result['headers'] ?? [];
                $body = $result['body'] ?? '';

                $response = $this->responseFactory->createResponse($status);
                foreach ($headers as $name => $value) {
                    $response = $response->withHeader($name, $value);
                }

                return $response->withBody($this->streamFactory->createStream($body));
            }
        };

        $crawler = new \Embed\Http\Crawler($client);

        $service = $this->getMockBuilder(OembedService::class)
            ->onlyMethods(['createCrawler'])
            ->getMock();
        $service->method('createCrawler')->willReturn($crawler);

        $cache = $this->createMock(\craft\cache\FileCache::class);
        $service->setCacheService($cache);

        $plugin = $this->createMock(\craft\base\Plugin::class);
        $plugin->method('getVersion')->willReturn('test-version');

        $pluginService = $this->createMock(\craft\services\Plugins::class);
        $pluginService->method('getPlugin')->with('oembed')->willReturn($plugin);
        $service->setPluginService($pluginService);

        $settings = new Settings();
        foreach ($settingsOverrides as $key => $value) {
            $settings->$key = $value;
        }
        $service->setSettings($settings);

        $service->setEventDispatcher($this->createMock(\wrav\oembed\Oembed::class));

        return $service;
    }

    protected function createEmbedAdapter(string $html, array $extra = []): EmbedAdapter
    {
        return new EmbedAdapter(array_merge(['html' => $html], $extra));
    }
}
