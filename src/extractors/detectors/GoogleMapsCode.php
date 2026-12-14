<?php

namespace wrav\oembed\extractors\detectors;

use Embed\Detectors\Code as Detector;
use Embed\EmbedCode;

/**
 * Custom Embed Code detector for Google Maps URLs.
 *
 * Uses Google's official Maps Embed API v1 when an API key is provided via the
 * `google_maps:key` setting, and falls back to keyless `output=embed` URLs otherwise.
 */
class GoogleMapsCode extends Detector
{
    public function detect(): ?EmbedCode
    {
        return parent::detect() ?: $this->detectGoogleMaps();
    }

    private function detectGoogleMaps(): ?EmbedCode
    {
        $apiKey = $this->extractor->getSetting('google_maps:key');
        $key = is_string($apiKey) && $apiKey !== '' ? $apiKey : null;

        $embedUrl = self::buildEmbedUrl((string)$this->extractor->getUri(), $key)
            ?: self::buildEmbedUrl((string)$this->extractor->getRequest()->getUri(), $key);

        if ($embedUrl === null) {
            return null;
        }

        return new EmbedCode(self::buildIframeHtml($embedUrl), 600, 450);
    }

    /**
     * Convert a Google Maps URL into an embeddable iframe URL.
     */
    public static function buildEmbedUrl(string $url, ?string $apiKey = null): ?string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (!preg_match('/^(?:(?:www|maps)\.)?google\.[a-z.]+$/i', $host)) {
            return null;
        }

        $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
        if (!str_starts_with($host, 'maps.') && !str_starts_with($path, '/maps')) {
            return null;
        }

        if (str_starts_with($path, '/maps/embed')) {
            return $url;
        }

        parse_str((string)(parse_url($url, PHP_URL_QUERY) ?? ''), $query);

        $atMatch = null;
        $atZoom = null;
        if (preg_match('/@(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?),(\d+(?:\.\d+)?)z/', $path, $matchedAt)) {
            $atMatch = $matchedAt;
            $atZoom = max(1, min(21, (int)round((float)$matchedAt[3])));
        }

        $queryZoom = !empty($query['z']) && is_numeric($query['z'])
            ? max(1, min(21, (int)$query['z']))
            : null;
        $zoom = $atZoom ?? $queryZoom;

        if (preg_match('#^/maps/place/([^/@]+)#', $path, $placeMatch)) {
            $place = trim(urldecode($placeMatch[1]));
            if ($place !== '') {
                return self::buildQueryEmbedUrl($place, $zoom, $apiKey, 'place');
            }
        }

        if (preg_match('#^/maps/dir/([^/@]+)/([^/@]+)#', $path, $dirMatch)) {
            $origin = trim(urldecode($dirMatch[1]));
            $destination = trim(urldecode($dirMatch[2]));
            if ($origin !== '' && $destination !== '') {
                if ($apiKey !== null && $apiKey !== '') {
                    return 'https://www.google.com/maps/embed/v1/directions?' . http_build_query([
                        'key' => $apiKey,
                        'origin' => $origin,
                        'destination' => $destination,
                    ]);
                }

                return 'https://maps.google.com/maps?' . http_build_query([
                    'saddr' => $origin,
                    'daddr' => $destination,
                    'output' => 'embed',
                ]);
            }
        }

        $searchQuery = null;
        if (preg_match('#^/maps/search/([^/@]+)#', $path, $searchMatch)) {
            $searchQuery = trim(urldecode($searchMatch[1]));
        } elseif (!empty($query['q']) && is_string($query['q'])) {
            $searchQuery = trim($query['q']);
        } elseif (!empty($query['query']) && is_string($query['query'])) {
            $searchQuery = trim($query['query']);
        }

        if ($searchQuery !== null && $searchQuery !== '') {
            return self::buildQueryEmbedUrl($searchQuery, $zoom, $apiKey, 'search');
        }

        if ($atMatch !== null) {
            $center = $atMatch[1] . ',' . $atMatch[2];
            if ($apiKey !== null && $apiKey !== '') {
                return 'https://www.google.com/maps/embed/v1/view?' . http_build_query([
                    'key' => $apiKey,
                    'center' => $center,
                    'zoom' => $atZoom,
                ]);
            }

            return 'https://maps.google.com/maps?' . http_build_query([
                'q' => $center,
                'z' => $atZoom,
                'output' => 'embed',
            ]);
        }

        return null;
    }

    private static function buildQueryEmbedUrl(string $q, ?int $zoom, ?string $apiKey, string $v1Endpoint): string
    {
        if ($apiKey !== null && $apiKey !== '') {
            $params = [
                'key' => $apiKey,
                'q' => $q,
            ];
            if ($zoom !== null) {
                $params['zoom'] = $zoom;
            }

            return 'https://www.google.com/maps/embed/v1/' . $v1Endpoint . '?' . http_build_query($params);
        }

        $params = [
            'q' => $q,
        ];
        if ($zoom !== null) {
            $params['z'] = $zoom;
        }
        $params['output'] = 'embed';

        return 'https://maps.google.com/maps?' . http_build_query($params);
    }

    public static function buildIframeHtml(string $embedUrl): string
    {
        return '<iframe src="' . htmlspecialchars($embedUrl, ENT_QUOTES, 'UTF-8') . '" width="600" height="450" style="border:0;" allowfullscreen="" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>';
    }
}
