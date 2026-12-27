<?php

declare(strict_types=1);

namespace Idno\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The member who is making a request, as Symfony Security sees them (named by the record id: `getUserIdentifier()`): built from the User entity the legacy session
 * already loaded (nothing is looked up), so it holds no more than the firewall needs. Every member has ROLE_USER;
 * ROLE_ADMIN only an administrator authenticated by the browser session (never one authenticated statelessly: a
 * signed API request, a bearer token, a plugin's hook: User::isAdmin() is false for those too).
 */
final class SessionUser implements UserInterface
{
    /**
     * @param string $id        the member's record id
     * @param string $handle    the member's handle
     * @param bool   $admin     whether the member is an administrator
     * @param bool   $stateless whether a signed request or token, not the browser session, signed them in
     */
    public function __construct(
        private readonly string $id,
        private readonly string $handle,
        private readonly bool $admin,
        private readonly bool $stateless = false,
    )
    {
    }

    /** Returns the member's record id, which is what identifies them to the security system. */
    public function getUserIdentifier(): string
    {
        return $this->id;
    }

    /**
     * The member's handle, as shown on the site.
     */
    public function getHandle(): string
    {
        return $this->handle;
    }

    /**
     * Whether a stateless credential (not the browser session) authenticated this member for the request.
     */
    public function isStateless(): bool
    {
        return $this->stateless;
    }

    /**
     * The security roles of the member.
     *
     * @return list<string> `ROLE_USER`, and `ROLE_ADMIN` too for an administrator whose request did not come in on a stateless credential
     */
    public function getRoles(): array
    {
        return $this->admin && !$this->stateless ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
    }
}
