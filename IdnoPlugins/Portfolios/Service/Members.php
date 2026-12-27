<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Service;

use Idno\Core\Session;
use Idno\Entities\RemoteUser;
use Idno\Entities\User;
use IdnoPlugins\Portfolios\Portfolio;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Who is asking, and the members whose portfolios are asked for.
 */
#[Autoconfigure(public: true)]
final class Members
{
    /**
     * Takes the security service that says who is signed in and the session that says whether the request was signed with a credential.
     */
    public function __construct(private readonly Security $security, private readonly Session $session)
    {
    }

    /**
     * The member signed in to a browser, or null. A request signed with an API key or an access token is nobody here: a credential for publishing must
     * not be enough to arrange someone's portfolios.
     */
    public function current(): ?User
    {
        if ($this->session->isAPIRequest()) {
            return null;
        }
        $id = (string) $this->security->getUser()?->getUserIdentifier();

        return Portfolio::isId($id) ? $this->find($id) : null;
    }

    /** A member of this site by record id, or null. */
    private function find(string $id): ?User
    {
        $member = User::getByID($id);

        return $member instanceof User && !($member instanceof RemoteUser) ? $member : null;
    }

    /**
     * The member a handle in an address names, or null: also for a member who is banned together with everything they posted, and for an account that is being
     * deleted, unless an administrator is looking. Their portfolios are not found, as their profile is not.
     */
    public function byHandle(string $handle): ?User
    {
        if ($handle === '' || $handle === '0' || strlen($handle) > 255) {
            return null;
        }
        $member = User::getByHandle(rawurldecode($handle));
        if (!($member instanceof User) || $member instanceof RemoteUser) {
            return null;
        }
        if (($member->isHiddenByBan() || $member->isClosed()) && !$this->session->isAdmin()) {
            return null;
        }

        return $member;
    }
}
