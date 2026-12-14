<?php

namespace wrav\oembed\extractors;

use Embed\Extractor as Base;

/**
 * Custom Embed Extractor for Google Maps URLs.
 */
class GoogleMapsExtractor extends Base
{
    public function createCustomDetectors(): array
    {
        return [
            'code' => new detectors\GoogleMapsCode($this),
        ];
    }
}
