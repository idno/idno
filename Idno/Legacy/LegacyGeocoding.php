<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Controller\Content\Geocoding;

/**
 * The `geocoder_url` setting of the site, as it is held: a fact, with no rule of its own.
 */
final class LegacyGeocoding implements Geocoding
{
    public function endpoint(): ?string
    {
        $value = Idno::site()->config()->geocoder_url;

        return $value === null ? null : (is_string($value) ? $value : '');
    }
}
