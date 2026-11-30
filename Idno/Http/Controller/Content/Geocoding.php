<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Content;

/**
 * What the place lookup asks the site: the address of the lookup its owner chose.
 */
interface Geocoding
{
    /**
     * The `geocoder_url` setting as the site holds it (boot configuration or stored): null when it is not set at all, and an empty string when the
     * owner switched the lookup off. Which of the two means what is the service's.
     */
    public function endpoint(): ?string;
}
