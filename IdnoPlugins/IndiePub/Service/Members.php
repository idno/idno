<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Entities\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The member who is making the request, as the entity the plugin's pages read and change.
 */
final class Members
{
    public function __construct(private readonly Security $security)
    {
    }

    /**
     * The signed-in member, or null when nobody is (a page with the member's gate is never reached by nobody; the check keeps a mistake in the gate
     * from acting as no one).
     */
    public function current(): ?User
    {
        $uuid = (string) $this->security->getUser()?->getUserIdentifier();
        if ($uuid === '') {
            return null;
        }
        $member = User::getByUUID($uuid);

        return $member instanceof User ? $member : null;
    }
}
