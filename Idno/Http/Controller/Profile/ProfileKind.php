<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Profile;

/**
 * A kind of post a profile can list: the category of a content type as it is written in an address (`photos`: the letters and hyphens the profile's route
 * takes), its name, the name of its icon and the entity classes it lists (its own, and the classes it lists beside it: a reply is a status update).
 */
final class ProfileKind
{
    /**
     * @param string       $slug    The kind as it is written in a profile's address: letters and hyphens, e.g. `photos`
     * @param string       $label   The name shown to people for the kind (the category title of the content type)
     * @param string       $icon    The name of the kind's icon, empty when it has none
     * @param list<string> $classes the entity classes the kind lists
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $label,
        public readonly string $icon,
        public readonly array $classes,
    )
    {
    }
}
