<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Entities\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The member who is making the request, as the entity the plugin's pages read and change.
 */
final class Members
{
    /**
     * Builds the service over the security layer that knows who is signed in.
     *
     * @param Security $security gives the signed-in user of the request
     */
    public function __construct(private readonly Security $security)
    {
    }

    /**
     * The signed-in member, or null when nobody is (a page with the member's gate is never reached by nobody; the check keeps a mistake in the
     * gate from acting as no one).
     */
    public function current(): ?User
    {
        $id = (string) $this->security->getUser()?->getUserIdentifier();
        if ($id === '') {
            return null;
        }
        $member = User::getByID($id);

        return $member instanceof User ? $member : null;
    }
}
