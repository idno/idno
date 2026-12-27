<?php

declare(strict_types=1);

namespace Idno\Storage;

/**
 * An AccessContext with fixed values, for tests. The default is an anonymous visitor: no user,
 * not an admin, read groups ['PUBLIC'], access control on.
 *
 * A value/helper class, not a container service (see config/services.php).
 */
final class FixedAccessContext implements AccessContext
{
    /**
     * Takes the values every method of the context answers with.
     *
     * @param list<string> $readAccessGroupIds The access values the user may read; the other arguments are the answers of the methods of the same name
     */
    public function __construct(
        private readonly ?string $currentUserId = null,
        private readonly bool $isAdmin = false,
        private readonly array $readAccessGroupIds = ['PUBLIC'],
        private readonly bool $ignoreAccess = false,
        private readonly array $closedOwners = [],
        private readonly array $siteContentClasses = [],
    )
    {
    }

    /** The record id of the signed-in user; null for an anonymous visitor. */
    public function currentUserId(): ?string
    {
        return $this->currentUserId;
    }

    /** Whether the user is an administrator. */
    public function isAdmin(): bool
    {
        return $this->isAdmin;
    }

    /** The access values the user may read. */
    public function readAccessGroupIds(): array
    {
        return $this->readAccessGroupIds;
    }

    /** Whether access control is switched off. */
    public function ignoreAccess(): bool
    {
        return $this->ignoreAccess;
    }

    /** The ids of the accounts that are being deleted. */
    public function closedOwners(): array
    {
        return $this->closedOwners;
    }

    /** The entity classes that are the site's own content, whoever owns them. */
    public function siteContentClasses(): array
    {
        return $this->siteContentClasses;
    }
}
