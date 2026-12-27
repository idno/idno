<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Core\Session;
use Idno\Entities\RemoteUser;
use Idno\Entities\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Who is asking, and members as the plugin finds them.
 */
#[Autoconfigure(public: true)]
final class Members
{
    /** Takes the security service that says who is signed in, and the session that says how the request was authenticated. */
    public function __construct(private readonly Security $security, private readonly Session $session)
    {
    }

    /**
     * The member signed in to a browser, or null. A request signed with an API key or an access token is nobody here: a credential for publishing
     * must not be enough to file reports, or to moderate, in someone's name.
     */
    public function current(): ?User
    {
        if ($this->session->isAPIRequest()) {
            return null;
        }
        $id = (string) $this->security->getUser()?->getUserIdentifier();

        return $id === '' ? null : self::find($id);
    }

    /** A member of this site by record id (not a member of another site, not a record of another kind), or null. */
    public static function find(string $id): ?User
    {
        if (!Text::isId($id)) {
            return null;
        }
        $member = User::getByID($id);

        return $member instanceof User && !($member instanceof RemoteUser) ? $member : null;
    }
}
