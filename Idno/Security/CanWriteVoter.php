<?php

declare(strict_types=1);

namespace Idno\Security;

use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Decides `SitePermission::WRITE`: the member making the request, and the site lets them write. Nobody is refused without asking the site (the legacy
 * application is built only for a member). The role voters abstain on this attribute, so a visitor is denied.
 *
 * It answers what a legacy page's `createGatekeeper()` did: somebody signed in, and the site's `canWrite()` (which a plugin can veto through
 * `canWrite/site`; a read-only member and a remote user cannot write). A request authenticated by a stateless credential is refused earlier by the account
 * pages' own rule, so for such a member the voter asks the site as it does for any other.
 *
 * The member asked about is the one the firewall found when the request began (the user the legacy session held then), because the permission is decided before
 * the page runs. A plugin that logs another member on or off during a page event (`page/ready`, `page/head`) is not seen by it: the voter still asks about the
 * first member, where the legacy gate asked about whoever was signed in when the handler ran.
 *
 * @extends Voter<string, null>
 */
final class CanWriteVoter extends Voter
{
    /**
     * Builds the voter around the service that says who may write.
     *
     * @param \Closure(): SiteWriters $writers the site's rule for who may write, fetched when the first vote is cast
     */
    public function __construct(
        #[AutowireServiceClosure(SiteWriters::class)]
        private readonly \Closure $writers,
    )
    {
    }

    /**
     * Whether the attribute asked about is the site's write permission, the only one this voter decides.
     */
    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === SitePermission::WRITE;
    }

    /**
     * Grants the write permission when the signed-in member may write on this site; a visitor with no session is refused.
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof SessionUser) {
            return false;
        }

        return ($this->writers)()->canWrite($user->getUserIdentifier());
    }
}
