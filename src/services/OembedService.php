<?php
/**
 * oEmbed plugin for Craft CMS 3.x
 *
 * A simple plugin to extract media information from websites, like youtube videos, twitter statuses or blog articles.
 *
 * @link      https://github.com/wrav
 * @copyright Copyright (c) 2017 reganlawton
 */

namespace wrav\oembed\services;

use craft;
use craft\base\Component;
use craft\helpers\Template;
use DOMDocument;
use Embed\Embed;
use Exception;
use wrav\oembed\adapters\EmbedAdapter;
use wrav\oembed\adapters\FallbackAdapter;
use wrav\oembed\events\BrokenUrlEvent;
use wrav\oembed\Oembed;

/**
 * OembedService Service
 *
 * @author    reganlawton
 * @package   Oembed
 * @since     1.0.0
 */
class OembedService extends Component
{
    private const YOUTUBE_PATTERN = '/(?:http|https)*?:*\/\/(?:www\.|)(?:youtube\.com|m\.youtube\.com|youtu\.be|youtube-nocookie\.com)/i';
    private const VIMEO_PATTERN = '/vimeo\.com/i';
    private const DEFAULT_USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    
    private const DEFAULT_CACHE_KEYS = [
        'title', 'description', 'url', 'type', 'tags', 'images', 'image',
        'imageWidth', 'imageHeight', 'code', 'width', 'height', 'aspectRatio',
        'authorName', 'authorUrl', 'providerName', 'providerUrl', 'providerIcons',
        'providerIcon', 'publishedDate', 'license', 'linkedData', 'feeds',
    ];
    
    private const SUCCESSFUL_CACHE_DURATION = 3600; // 1 hour
    private const FAILED_CACHE_DURATION = 900; // 15 minutes
    
    // Dependencies - can be injected for testing
    private $cacheService;
    private $pluginService;
    private $settings;
    private $eventDispatcher;

    /**
     * Constructor allows dependency injection for testing
     */
    public function __construct($config = [])
    {
        parent::__construct($config);
        
        // Initialize dependencies - can be overridden for testing
        $this->cacheService = $this->cacheService ?? Craft::$app->cache;
        $this->pluginService = $this->pluginService ?? Craft::$app->plugins;
        $this->settings = $this->settings ?? Oembed::getInstance()->getSettings();
        $this->eventDispatcher = $this->eventDispatcher ?? Oembed::getInstance();
    }

    /**
     * Set cache service (for testing)
     */
    public function setCacheService($cacheService): void
    {
        $this->cacheService = $cacheService;
    }

    /**
     * Set plugin service (for testing)
     */
    public function setPluginService($pluginService): void
    {
        $this->pluginService = $pluginService;
    }

    /**
     * Set settings (for testing)
     */
    public function setSettings($settings): void
    {
        $this->settings = $settings;
    }

    /**
     * Set event dispatcher (for testing)
     */
    public function setEventDispatcher($eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * @param string $url
     * @param array $options
     * @param array $cacheProps
     * @return string|null
     */
    public function render($url, array $options = [], array $cacheProps = [])
    {
        $media = $this->embed($url, $options, $cacheProps);

        if (empty($media)) {
            return null;
        }

        $code = $media->code ?? $media->html ?? '';
        return Template::raw($code);
    }

    /**
     * Normalize a URL by adding https:// when no scheme is present.
     */
    private function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            return $url;
        }

        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        if (str_starts_with($url, '//')) {
            return 'https:' . $url;
        }

        return 'https://' . $url;
    }

    /**
     * @param string $input 
     * @param array $options
     * @return string 
     */
    public function parseTags(string $input, array $options = [], array $cacheProps = [])
    {
        if (empty($input)) {
            return '';
        }
        
        $output = preg_replace_callback('/\<oembed\s(?:.*?)url="(.*?)"(?:.*?)>(?:.*?)<\/oembed>/i', function($matches) use ($options, $cacheProps) {
            $url = $matches[1];
            return $this->render($url, $options, $cacheProps);
        }, $input);

        return $output;
    }

    /**
     * Generate cache key for the embed request
     */
    protected function generateCacheKey(string $url, array $options, array $cacheProps): string
    {
        // Additional safety check (should not be needed after embed() method fix)
        $url = $url ?: '';
        
        try {
            $hash = md5(json_encode($options)) . md5(json_encode($cacheProps));
        } catch (\Exception $exception) {
            $hash = '';
        }
        
        $plugin = $this->pluginService->getPlugin('oembed');
        return $url . '_' . $plugin->getVersion() . '_' . $hash;
    }

    /**
     * Get embed data from cache if available
     */
    private function getCachedEmbed(string $cacheKey)
    {
        if ($this->settings->enableCache && $this->cacheService->exists($cacheKey)) {
            return $this->cacheService->get($cacheKey);
        }
        return null;
    }

    /**
     * Set up options with Facebook API key if available
     */
    protected function prepareOptions(array $options): array
    {
        if ($this->settings->facebookKey) {
            $options['facebook']['key'] = $this->settings->facebookKey;
        }
        return $options;
    }

    /**
     * Create embed using the Embed library
     */
    protected function createEmbed(string $url, array $options, array $factories): ?EmbedAdapter
    {
        $crawler = null;

        try {
            array_multisort($options);
            
            // Create a custom crawler with cookie settings
            $curlClient = new \Embed\Http\CurlClient();
            $cookieSettings = $this->getCookieSettings();
            $curlClient->setSettings($cookieSettings);
            
            $crawler = new \Embed\Http\Crawler($curlClient);
            $crawler->addDefaultHeaders([
                'User-Agent' => self::DEFAULT_USER_AGENT,
            ]);
            $embed = new Embed($crawler);
        
            // Add custom factories
            if (count($factories) > 0) {
                foreach ($factories as $factory) {
                    $embed->getExtractorFactory()->addAdapter($factory['domain'], $factory['extractor']::class);
                }
            }

            $infos = $embed->get($url ?: "");
            $infos->setSettings($options);
            $data = $infos->getOEmbed()->all();

            if (empty($data) && $this->extractYouTubeVideoId($url) !== null) {
                $directData = $this->fetchYouTubeOembed($crawler, $url);
                if (!empty($directData)) {
                    $data = $directData;
                }
            }

            return new EmbedAdapter($data, $infos);
        } catch (Exception $e) {
            $this->logError($e->getMessage());

            if ($crawler !== null && $this->extractYouTubeVideoId($url) !== null) {
                $directData = $this->fetchYouTubeOembed($crawler, $url);
                if (!empty($directData)) {
                    return new EmbedAdapter($directData);
                }
            }

            $this->triggerBrokenUrlEvent($url);
            return null;
        }
    }

    /**
     * Fetch oEmbed metadata directly from YouTube's oEmbed endpoint.
     */
    protected function fetchYouTubeOembed(\Embed\Http\Crawler $crawler, string $url): array
    {
        $videoId = $this->extractYouTubeVideoId($url);
        if ($videoId === null) {
            return [];
        }

        try {
            $endpoint = 'https://www.youtube.com/oembed?' . http_build_query([
                'url' => 'https://www.youtube.com/watch?v=' . $videoId,
                'format' => 'json',
            ]);

            $request = $crawler->createRequest('GET', $endpoint);
            $response = $crawler->sendRequest($request);

            if ($response->getStatusCode() !== 200) {
                return [];
            }

            $data = json_decode((string)$response->getBody(), true);
            return is_array($data) && !empty($data['html']) ? $data : [];
        } catch (\Throwable $e) {
            $this->logError($e->getMessage());
            return [];
        }
    }

    /**
     * Extract a validated 11-character YouTube video ID from supported URL formats.
     */
    protected function extractYouTubeVideoId(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $path = trim($parts['path'] ?? '', '/');
        $segments = $path === '' ? [] : explode('/', $path);
        $videoId = null;

        if (in_array($host, ['youtu.be', 'www.youtu.be'], true)) {
            $videoId = $segments[0] ?? null;
        } elseif (in_array($host, [
            'youtube.com',
            'www.youtube.com',
            'm.youtube.com',
            'music.youtube.com',
            'youtube-nocookie.com',
            'www.youtube-nocookie.com',
        ], true)) {
            $firstSegment = strtolower($segments[0] ?? '');
            if ($firstSegment === 'watch') {
                parse_str($parts['query'] ?? '', $query);
                $videoId = is_string($query['v'] ?? null) ? $query['v'] : null;
            } elseif (in_array($firstSegment, ['embed', 'v', 'shorts', 'live'], true)) {
                $videoId = $segments[1] ?? null;
            }
        }

        if ($videoId === null || !preg_match('/^[a-zA-Z0-9_-]{11}$/', $videoId)) {
            return null;
        }

        return $videoId;
    }

    /**
     * Parse a YouTube timestamp parameter (e.g. "90", "90s", "1m30s", "1h2m3s") into seconds.
     */
    protected function parseYouTubeTimestamp(string $timestamp): ?int
    {
        if (ctype_digit($timestamp)) {
            $seconds = (int)$timestamp;
            return $seconds > 0 ? $seconds : null;
        }

        if (preg_match('/^(?:(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/i', $timestamp, $matches)) {
            $hours = !empty($matches[1]) ? (int)$matches[1] : 0;
            $minutes = !empty($matches[2]) ? (int)$matches[2] : 0;
            $secs = !empty($matches[3]) ? (int)$matches[3] : 0;
            $total = ($hours * 3600) + ($minutes * 60) + $secs;
            return $total > 0 ? $total : null;
        }

        return null;
    }

    /**
     * Resolve the iframe src URL for fallback rendering, converting YouTube watch/short URLs to /embed/{id}.
     */
    protected function getFallbackIframeUrl(string $url): string
    {
        $videoId = $this->extractYouTubeVideoId($url);
        if ($videoId === null) {
            return $url;
        }

        $embedUrl = 'https://www.youtube.com/embed/' . $videoId;
        $parts = parse_url($url);
        $preserved = [];

        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);

            if (!empty($query['list']) && is_string($query['list'])) {
                $preserved['list'] = $query['list'];
            }

            if (isset($query['start']) && is_numeric($query['start']) && (int)$query['start'] > 0) {
                $preserved['start'] = (int)$query['start'];
            } elseif (!empty($query['t']) && is_string($query['t'])) {
                $start = $this->parseYouTubeTimestamp($query['t']);
                if ($start !== null) {
                    $preserved['start'] = $start;
                }
            }
        }

        if (!empty($preserved)) {
            $embedUrl .= '?' . http_build_query($preserved);
        }

        return $embedUrl;
    }

    /**
     * Build fallback iframe HTML for a URL when oEmbed extraction fails or returns empty data.
     */
    protected function buildFallbackIframeHtml(string $url): ?string
    {
        if (empty($url)) {
            return null;
        }

        if ($this->extractYouTubeVideoId($url) !== null) {
            $embedUrl = $this->getFallbackIframeUrl($url);
            return '<iframe src="' . htmlspecialchars($embedUrl, ENT_QUOTES, 'UTF-8') . '" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen=""></iframe>';
        }

        return '<iframe src="' . $url . '"></iframe>';
    }

    /**
     * Create fallback adapter when embed fails
     */
    private function createFallbackAdapter(string $url): FallbackAdapter
    {
        return new FallbackAdapter([
            'html' => $this->buildFallbackIframeHtml($url)
        ]);
    }

    /**
     * Log error message
     */
    private function logError(string $message): void
    {
        Craft::info($message, 'oembed');
    }

    /**
     * Trigger broken URL event if notifications are enabled
     */
    private function triggerBrokenUrlEvent(string $url): void
    {
        if (!$this->settings->enableNotifications) {
            return;
        }

        // Validate URL before triggering event
        if (!$url || trim($url) === '') {
            Craft::warning('triggerBrokenUrlEvent: Cannot trigger event for empty URL', 'oembed');
            return;
        }

        Craft::info('triggerBrokenUrlEvent: Triggering broken URL event for: ' . $url, 'oembed');

        $this->eventDispatcher->trigger(Oembed::EVENT_BROKEN_URL_DETECTED, new BrokenUrlEvent([
            'url' => trim($url),
        ]));
    }

    /**
     * Get cookie settings for the embed library
     */
    private function getCookieSettings(): array
    {
        $settings = [];

        // Set custom cookies path if configured and writable
        if (!empty($this->settings->cookiesPath)) {
            $cookiesDir = rtrim($this->settings->cookiesPath, '/');
            if (!is_dir($cookiesDir)) {
                @mkdir($cookiesDir, 0755, true);
            }
            if (is_dir($cookiesDir) && is_writable($cookiesDir)) {
                $settings['cookies_path'] = $cookiesDir . '/embed-cookies.txt';
                return $settings;
            }
        }

        // Use plugin-specific Craft temp directory when available and writable
        try {
            $tempDir = Craft::$app->getPath()->getTempPath() . '/oembed-cookies';
            if (!is_dir($tempDir)) {
                @mkdir($tempDir, 0755, true);
            }
            if (is_dir($tempDir) && is_writable($tempDir)) {
                $settings['cookies_path'] = $tempDir . '/embed-cookies.txt';
                return $settings;
            }
        } catch (\Throwable $e) {
            Craft::warning('Unable to initialize Craft temp cookie directory: ' . $e->getMessage(), 'oembed');
        }

        // Fallback to system temp directory
        $sysTempDir = rtrim(sys_get_temp_dir(), '/');
        if ($sysTempDir !== '' && is_dir($sysTempDir) && is_writable($sysTempDir)) {
            $settings['cookies_path'] = $sysTempDir . '/embed-cookies.txt';
        }

        return $settings;
    }

    /**
     * Clean up old cookie files
     */
    public function cleanupCookieFiles(): int
    {
        if (!$this->settings->enableCookieCleanup) {
            return 0;
        }

        $deletedCount = 0;
        $maxAge = $this->settings->cookieMaxAge;
        $cutoffTime = time() - $maxAge;

        // Define directories to clean
        $dirsToClean = [
            sys_get_temp_dir()
        ];

        try {
            $dirsToClean[] = Craft::$app->getPath()->getTempPath() . '/oembed-cookies';
        } catch (\Throwable $e) {
            Craft::warning('Unable to resolve Craft temp path during cookie cleanup: ' . $e->getMessage(), 'oembed');
        }

        // Add custom cookies path if set
        if (!empty($this->settings->cookiesPath)) {
            $dirsToClean[] = rtrim($this->settings->cookiesPath, '/');
        }

        foreach ($dirsToClean as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            try {
                $files = glob($dir . '/embed-cookie*.txt');
                if ($files) {
                    foreach ($files as $file) {
                        if (is_file($file) && filemtime($file) < $cutoffTime) {
                            if (@unlink($file)) {
                                $deletedCount++;
                                Craft::info("Cleaned up cookie file: {$file}", 'oembed');
                            }
                        }
                    }
                }
            } catch (\Exception $e) {
                Craft::warning("Failed to cleanup cookies in {$dir}: " . $e->getMessage(), 'oembed');
            }
        }

        if ($deletedCount > 0) {
            Craft::info("Cookie cleanup completed: {$deletedCount} files removed", 'oembed');
        }

        return $deletedCount;
    }

    /**
     * Process DOM and apply options to iframe
     */
    private function processDomAndApplyOptions($media, array $data, string $url, array $options)
    {
        try {
            $dom = new DOMDocument;
            $html = $this->prepareHtml($media, $data, $url);
            
            // Skip DOM processing if HTML is empty
            if (empty($html)) {
                return $media;
            }
            
            $dom->loadHTML($html);

            $iframe = $dom->getElementsByTagName('iframe')->item(0);
            if (!$iframe) {
                return $media;
            }

            $src = $iframe->getAttribute('src');
            $src = $this->processIframeSrc($src, $options, $url);
            $iframe->setAttribute('src', $src);

            $this->applyGdprAttributes($iframe, $src);
            $this->applyIframeAttributes($iframe, $options, $media);

            $mainElement = $this->getMainElement($dom);
            $code = $dom->saveXML($mainElement, LIBXML_NOEMPTYTAG);

            $media->code = $code;
            $media->url = $media->url ?: $url;

            return $media;
        } catch (\Exception $exception) {
            $this->logError($exception->getMessage());
            return $media;
        }
    }

    /**
     * Prepare HTML for DOM processing
     */
    private function prepareHtml($media, array $data, string $url): string
    {
        $html = $media->getCode() ?: null;

        if (empty($html) || empty((string)$url)) {
            return empty((string)$url) ? '' : ($this->buildFallbackIframeHtml($url) ?? '');
        }

        $html = $data['html'];
        $html = mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8');
        return preg_replace('/&(?!#?[a-z0-9]+;)/i', '&amp;', $html);
    }

    /**
     * Process iframe src with options and GDPR
     */
    protected function processIframeSrc(string $src, array $options, string $url): string
    {
        $src = $this->manageGDPR($src);
        $src = $this->addQueryParameterBase($src);
        $src = $this->applyUrlParameters($src, $options);
        $src = $this->handleYouTubeLooping($src, $url);
        
        return $src;
    }

    /**
     * Add base query parameter if none exists
     */
    private function addQueryParameterBase(string $src): string
    {
        if (!preg_match('/\?(.*)$/i', $src)) {
            $src .= "?";
        }
        return $src;
    }

    /**
     * Apply URL parameters from options
     */
    private function applyUrlParameters(string $src, array $options): string
    {
        // Apply params
        if (!empty($options['params'])) {
            foreach ((array)$options['params'] as $key => $value) {
                if (is_array($value)) {
                    continue;
                }
                $src = preg_replace('/\?(.*)$/i', '?' . $key . '=' . $value . '&${1}', $src);
            }
        }

        // Apply individual parameters
        $parameters = ['autoplay', 'loop', 'autopause', 'rel'];
        foreach ($parameters as $param) {
            if (!empty($options[$param]) && strpos($src, $param . '=') === false && $src) {
                $value = !!$options[$param] ? '1' : '0';
                $src = preg_replace('/\?(.*)$/i', '?' . $param . '=' . $value . '&${1}', $src);
            }
        }

        return $src;
    }

    /**
     * Handle YouTube looping special case
     */
    private function handleYouTubeLooping(string $src, string $url): string
    {
        preg_match(self::YOUTUBE_PATTERN, $url, $ytMatch, PREG_OFFSET_CAPTURE);

        if (count($ytMatch) && strpos($src, 'loop=1') !== false) {
            preg_match('/\/embed\/([^?]+)/', $src, $ytCode);
            if (count($ytCode)) {
                $src = preg_replace('/\?(.*)$/i', '?playlist=' . $ytCode[1] . '&${1}', $src);
            }
        }

        return $src;
    }

    /**
     * Apply GDPR attributes to iframe
     */
    private function applyGdprAttributes($iframe, string $src): void
    {
        if ($this->settings->enableGdprCookieBot) {
            $iframe->setAttribute('data-cookieblock-src', $src);
            $iframe->setAttribute('data-cookieconsent', 'marketing');
            $iframe->removeAttribute('src');
        }
    }

    /**
     * Apply iframe attributes and dimensions
     */
    private function applyIframeAttributes($iframe, array $options, $media): void
    {
        // Width/Height overrides
        if (!empty($options['width']) && is_int($options['width'])) {
            $iframe->setAttribute('width', $options['width']);
        }
        if (!empty($options['height']) && is_int($options['height'])) {
            $iframe->setAttribute('height', $options['height']);
        }

        // Apply custom attributes
        if (!empty($options['attributes'])) {
            foreach ((array)$options['attributes'] as $key => $value) {
                $iframe->setAttribute($key, $value);
                if (in_array($key, ['width', 'height'])) {
                    $media->$key = $value;
                }
            }
        }
    }

    /**
     * Get main DOM element for output
     */
    private function getMainElement(DOMDocument $dom)
    {
        $bodyItem = $dom->getElementsByTagName('body')->item(0);
        if ($bodyItem === null) {
            return $dom->getElementsByTagName('iframe')->item(0);
        }

        if ($bodyItem->childNodes->count() === 1) {
            return $bodyItem->childNodes->item(0);
        }

        // Multiple children, wrap in div
        $mainElement = $dom->createElement('div');
        $bodyChildren = [];
        foreach ($bodyItem->childNodes as $child) {
            $bodyChildren[] = $child;
        }
        foreach ($bodyChildren as $child) {
            $mainElement->appendChild($child);
        }
        $bodyItem->appendChild($mainElement);

        return $mainElement;
    }

    /**
     * Cache the embed result
     */
    private function cacheEmbed($media, string $cacheKey, array $cacheProps): void
    {
        if (!$this->settings->enableCache) {
            return;
        }

        $duration = $media instanceof FallbackAdapter ? 
            self::FAILED_CACHE_DURATION : 
            self::SUCCESSFUL_CACHE_DURATION;

        $cacheKeys = array_unique(array_merge(self::DEFAULT_CACHE_KEYS, $cacheProps));

        // Ensure all keys are set to avoid errors
        foreach ($cacheKeys as $key) {
            try {
                $media->{$key} = $media->{$key};
            } catch (\Exception $e) {
                $media->{$key} = null;
            }
        }

        $this->cacheService->set($cacheKey, json_decode(json_encode($media)), $duration);
    }

    /**
     * Main embed method - now much cleaner and testable
     * 
     * @param string $url
     * @param array $options
     * @param array $cacheProps
     * @param array $factories
     * @return mixed
     */
    public function embed($url, array $options = [], array $cacheProps = [], $factories = [])
    {
        // Normalize null/empty URLs immediately to prevent type errors
        $url = $url ?: '';

        if (is_string($url)) {
            // Reject HTML embed codes before attempting any fetch (fixes #181)
            $trimmed = trim($url);
            if ($trimmed !== strip_tags($trimmed)) {
                return null;
            }

            $url = $this->normalizeUrl($url);
        }

        // Check cache first
        $cacheKey = $this->generateCacheKey($url, $options, $cacheProps);
        $cachedResult = $this->getCachedEmbed($cacheKey);
        if ($cachedResult !== null) {
            return $cachedResult;
        }

        // Prepare options with API keys
        $options = $this->prepareOptions($options);

        // Try to create embed, fallback if it fails
        $media = $this->createEmbed($url, $options, $factories);
        if ($media === null) {
            $media = $this->createFallbackAdapter($url);
        }

        // Process DOM and apply options
        $data = $media instanceof EmbedAdapter ? ($media->data ?? []) : [];
        if (empty($data)) {
            $data = ['html' => $this->buildFallbackIframeHtml($url)];
        }

        $media = $this->processDomAndApplyOptions($media, $data, $url, $options);

        // Cache the result
        $this->cacheEmbed($media, $cacheKey, $cacheProps);

        return $media ?? [];
    }

    /**
     * Apply GDPR-compliant URL modifications
     */
    protected function manageGDPR(string $url): string
    {
        if (!$this->settings->enableGdpr) {
            return $url;
        }

        // Handle YouTube URLs - convert to no-cookie domain
        if (preg_match(self::YOUTUBE_PATTERN, $url)) {
            return preg_replace(self::YOUTUBE_PATTERN, 'https://www.youtube-nocookie.com', $url);
        }

        // Handle Vimeo URLs - add DNT parameter
        if (preg_match(self::VIMEO_PATTERN, $url)) {
            return $this->addVimeoDntParameter($url);
        }

        return $url;
    }

    /**
     * Add DNT (Do Not Track) parameter to Vimeo URLs
     */
    private function addVimeoDntParameter(string $url): string
    {
        // If DNT parameter already exists, ensure it's set to 1
        if (strpos($url, 'dnt=') !== false) {
            return preg_replace('/(dnt=(1|0))/i', 'dnt=1', $url);
        }

        // Add DNT parameter
        if (strpos($url, '?') !== false) {
            return preg_replace('/(\?(.*))$/i', '?dnt=1&${2}', $url);
        } else {
            return $url . '?dnt=1';
        }
    }
}
