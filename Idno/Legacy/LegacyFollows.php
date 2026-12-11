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
 * What the follow bookmarklet asks the site, over the legacy clients, finders and entities: what `Idno\Pages\Account\Settings\Following\Bookmarklet`
 * asked, moved here unchanged. Facts and writes; the rules are the service's.
 */
final class LegacyFollows implements Follows
{
    public function fetch(string $url): ?string
    {
        // a URL a member typed: through the remote client, which refuses a private or reserved address on every hop
        $content = Webservice::safeSend('get', $url)['content'] ?? null;

        return is_string($content) && $content !== '' ? $content : null;
    }

    public function items(string $content, string $url): ?array
    {
        $parsed = (new \Mf2\Parser($content, $url))->parse();

        return is_array($parsed) && is_array($parsed['items'] ?? null) ? array_values($parsed['items']) : null;
    }

    public function known(string $address): ?User
    {
        // an address this site gave a member (its profile, the id it was published with) names the record through the resolver
        $named = Idno::container()->get(RecordResolver::class)->resolve($address);
        $local = $named !== null && $named->kind === ResolvedRecord::ENTITY ? User::getByID($named->id) : false;
        $found = $local instanceof User ? $local : (User::getByProfileURL($address) ?: RemoteUser::getByProfileURL($address));

        return $found instanceof User ? $found : null;
    }

    public function isOnThisSite(string $address): bool
    {
        // the rule webmentions use for the site's own host, and for the hosts it was served at before: any letter case, a trailing dot, any scheme or port
        return Idno::container()->get(LegacyIdentityAddresses::class)->current()->isOnSiteHost($address);
    }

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

    public function follow(User $member, User $person): FollowOutcome
    {
        if (!$member->addFollowing($person)) {
            return FollowOutcome::AlreadyFollowing;
        }

        return $member->save() ? FollowOutcome::Followed : FollowOutcome::NotSaved;
    }

    public function nameOf(User $person): string
    {
        return (string) $person->getTitle();
    }
}
