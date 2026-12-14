<?php

namespace wrav\oembed\extractors;

use Embed\Extractor as Base;

/**
 * Custom Embed Extractor for OpenStreetMap URLs.
 */
class OpenStreetMapExtractor extends Base
{
    public function createCustomDetectors(): array
    {
        return [
            'code' => new detectors\OpenStreetMapCode($this),
        ];
    }
}
