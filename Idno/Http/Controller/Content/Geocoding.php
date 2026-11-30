<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Content;

/**
 * What the place lookup asks the site: the addresses of the lookups its owner chose, and who is asking.
 */
interface Geocoding
{
    /**
     * The `geocoder_url` setting as the site holds it (boot configuration or stored): null when it is not set at all, and an empty string when the
     * owner switched the lookup off. Which of the two means what is the service's.
     */
    public function endpoint(): ?string;

    /**
     * The `geocoder_search_url` setting as the site holds it: null when it is not set (the search address is then made from the reverse address), an
     * empty string when set empty.
     */
    public function searchEndpoint(): ?string;

    /**
     * Who is asking: the signed-in member's uuid, or an empty string for nobody.
     */
    public function member(): string;
}
