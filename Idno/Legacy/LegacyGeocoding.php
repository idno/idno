<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Controller\Content\Geocoding;

/**
 * Adapts the location picker to the site's settings: the `geocoder_url` and `geocoder_search_url` settings as they are stored (null when unset, an
 * empty string when set to something that is not text), and who is signed in. It holds facts and has no rule of its own.
 */
final class LegacyGeocoding implements Geocoding
{
    /**
     * The address of the geocoding service that turns coordinates into a place name, from `geocoder_url`.
     */
    public function endpoint(): ?string
    {
        $value = Idno::site()->config()->geocoder_url;

        return $value === null ? null : (is_string($value) ? $value : '');
    }

    /**
     * The address of the geocoding service that searches for a place by name, from `geocoder_search_url`.
     */
    public function searchEndpoint(): ?string
    {
        $value = Idno::site()->config()->geocoder_search_url;

        return $value === null ? null : (is_string($value) ? $value : '');
    }

    /**
     * The record id of the signed-in member, or an empty string when nobody is signed in.
     */
    public function member(): string
    {
        return (string) Idno::site()->session()->currentUserId();
    }
}
