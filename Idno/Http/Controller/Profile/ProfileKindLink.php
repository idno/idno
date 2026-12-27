<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Profile;

/**
 * One link of the row of kinds on a profile (`entity/User/profile/types`): where it leads, what it is called, the name of its icon (empty for the
 * default) and whether it is the page being shown.
 */
final class ProfileKindLink
{
    /**
     * @param string $url Where the link leads
     * @param string $label What the link is called
     * @param string $icon The name of the link's icon; empty for the default
     * @param bool $active Whether this is the page being shown
     */
    public function __construct(
        public readonly string $url,
        public readonly string $label,
        public readonly string $icon,
        public readonly bool $active,
    )
    {
    }
}
