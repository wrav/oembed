<?php

namespace wrav\oembed\extractors\detectors;

use Embed\Detectors\Code as Detector;
use Embed\EmbedCode;

/**
 * Custom Embed Code detector for OpenStreetMap URLs.
 *
 * Converts share/map URLs with `#map=zoom/lat/lng` or `mlat`/`mlon` coordinates
 * into frameable `export/embed.html` URLs.
 */
class OpenStreetMapCode extends Detector
{
    public function detect(): ?EmbedCode
    {
        return parent::detect() ?: $this->detectOpenStreetMap();
    }

    private function detectOpenStreetMap(): ?EmbedCode
    {
        $uri = $this->extractor->getUri();
        $requestUri = $this->extractor->getRequest()->getUri();

        if ($uri->getFragment() === '' && $requestUri->getFragment() !== '' && strtolower($uri->getHost()) === strtolower($requestUri->getHost())) {
            $uri = $uri->withFragment($requestUri->getFragment());
        }

        $embedUrl = self::buildEmbedUrl((string)$uri)
            ?: self::buildEmbedUrl((string)$requestUri);

        if ($embedUrl === null) {
            return null;
        }

        return new EmbedCode(self::buildIframeHtml($embedUrl), 600, 450);
    }

    /**
     * Convert an OpenStreetMap URL into an embeddable `/export/embed.html` URL.
     */
    public static function buildEmbedUrl(string $url): ?string
    {
        $host = strtolower((string)parse_url($url, PHP_URL_HOST));
        if (!in_array($host, ['openstreetmap.org', 'www.openstreetmap.org', 'osm.org', 'www.osm.org'], true)) {
            return null;
        }

        $path = (string)(parse_url($url, PHP_URL_PATH) ?? '');
        if (str_starts_with($path, '/export/embed.html')) {
            return $url;
        }

        $fragment = (string)(parse_url($url, PHP_URL_FRAGMENT) ?? '');
        parse_str((string)(parse_url($url, PHP_URL_QUERY) ?? ''), $query);

        $zoom = null;
        $lat = null;
        $lng = null;

        if ($fragment !== '' && preg_match('/(?:^|&)map=(\d+)\/(-?\d+(?:\.\d+)?)\/(-?\d+(?:\.\d+)?)/', $fragment, $matches)) {
            $zoom = (int)$matches[1];
            $lat = (float)$matches[2];
            $lng = (float)$matches[3];
        }

        if (isset($query['mlat'], $query['mlon']) && is_numeric($query['mlat']) && is_numeric($query['mlon'])) {
            $lat = (float)$query['mlat'];
            $lng = (float)$query['mlon'];
            if ($zoom === null) {
                $zoom = isset($query['zoom']) && is_numeric($query['zoom']) ? (int)$query['zoom'] : 14;
            }
        }

        if ($lat === null || $lng === null || $lat < -85.0511 || $lat > 85.0511 || $lng < -180.0 || $lng > 180.0) {
            return null;
        }

        $zoom = max(1, min(19, (int)($zoom ?? 14)));
        $lonDelta = min(180.0, (180.0 / pow(2, $zoom)) * 1.5);
        $latDelta = min(85.0, $lonDelta * max(0.1, cos(deg2rad($lat))) * 0.75);

        $minLat = max(-85.0511, $lat - $latDelta);
        $maxLat = min(85.0511, $lat + $latDelta);
        $minLon = max(-180.0, $lng - $lonDelta);
        $maxLon = min(180.0, $lng + $lonDelta);

        $bbox = sprintf('%.5F,%.5F,%.5F,%.5F', $minLon, $minLat, $maxLon, $maxLat);
        $marker = sprintf('%.5F,%.5F', $lat, $lng);

        return 'https://www.openstreetmap.org/export/embed.html?' . http_build_query([
            'bbox' => $bbox,
            'layer' => 'mapnik',
            'marker' => $marker,
        ]);
    }

    public static function buildIframeHtml(string $embedUrl): string
    {
        return '<iframe src="' . htmlspecialchars($embedUrl, ENT_QUOTES, 'UTF-8') . '" width="600" height="450" style="border:0;" loading="lazy"></iframe>';
    }
}
