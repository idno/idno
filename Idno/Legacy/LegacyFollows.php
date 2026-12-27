<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Core\Webservice;
use Idno\Entities\RemoteUser;
use Idno\Entities\User;
use Idno\Http\Controller\Account\FollowOutcome;
use Idno\Http\Controller\Account\Follows;
use Idno\Identity\RecordResolver;
use Idno\Identity\ResolvedRecord;

/**
 * Adapts the follow bookmarklet to the legacy application: it fetches the page of the person a member wants to follow, reads its microformats, finds the
 * account that address belongs to (on this site or a remote one that was seen before), makes a remote account when there is none, and records the follow.
 * It holds facts and writes only. The rules about what to accept are the service's.
 */
final class LegacyFollows implements Follows
{
    /**
     * The page at the address, or null when it cannot be fetched or is empty. The address is one a member typed, so it is fetched through the remote client, which refuses private and reserved addresses.
     */
    public function fetch(string $url): ?string
    {
        // a URL a member typed: through the remote client, which refuses a private or reserved address on every hop
        $content = Webservice::safeSend('get', $url)['content'] ?? null;

        return is_string($content) && $content !== '' ? $content : null;
    }

    /**
     * The microformats2 items of the page, or null when it could not be parsed.
     */
    public function items(string $content, string $url): ?array
    {
        $parsed = (new \Mf2\Parser($content, $url))->parse();

        return is_array($parsed) && is_array($parsed['items'] ?? null) ? array_values($parsed['items']) : null;
    }

    /**
     * The account an address belongs to, local or remote, or null when the site has seen none.
     */
    public function known(string $address): ?User
    {
        // an address this site gave a member (its profile, the id it was published with) names the record through the resolver
        $named = Idno::container()->get(RecordResolver::class)->resolve($address);
        $local = $named !== null && $named->kind === ResolvedRecord::ENTITY ? User::getByID($named->id) : false;
        $found = $local instanceof User ? $local : (User::getByProfileURL($address) ?: RemoteUser::getByProfileURL($address));

        return $found instanceof User ? $found : null;
    }

    /**
     * Whether the address is on the site's own host (or one it was served at before).
     */
    public function isOnThisSite(string $address): bool
    {
        // the rule webmentions use for the site's own host, and for the hosts it was served at before: any letter case, a trailing dot, any scheme or port
        return Idno::container()->get(LegacyIdentityAddresses::class)->current()->isOnSiteHost($address);
    }

    /**
     * Saves a new remote account for the address. Null when it cannot be saved.
     */
    public function createRemote(string $address, string $name, string $nickname, string $email): ?User
    {
        Idno::site()->logging()->debug('Creating new remote user');
        $person = new RemoteUser();
        $person->setTitle($name);
        $person->setHandle($nickname);
        $person->email = $email;
        $person->setUrl($address);

        return $person->save() ? $person : null;
    }

    /**
     * Adds the person to who the member follows and saves the member. Says whether the member already followed them, followed them now, or could not be saved.
     */
    public function follow(User $member, User $person): FollowOutcome
    {
        if (!$member->addFollowing($person)) {
            return FollowOutcome::AlreadyFollowing;
        }

        return $member->save() ? FollowOutcome::Followed : FollowOutcome::NotSaved;
    }

    /**
     * The name the person is shown under.
     */
    public function nameOf(User $person): string
    {
        return (string) $person->getTitle();
    }
}
