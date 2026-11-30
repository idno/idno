<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Controller\Content\Geocoding;

/**
 * The `geocoder_url` and `geocoder_search_url` settings of the site, as they are held, and who is signed in: facts, with no rule of their own.
 */
final class LegacyGeocoding implements Geocoding
{
    public function endpoint(): ?string
    {
        $value = Idno::site()->config()->geocoder_url;

        return $value === null ? null : (is_string($value) ? $value : '');
    }

    public function searchEndpoint(): ?string
    {
        $value = Idno::site()->config()->geocoder_search_url;

        return $value === null ? null : (is_string($value) ? $value : '');
    }

    public function member(): string
    {
        return (string) Idno::site()->session()->currentUserUUID();
    }
}
