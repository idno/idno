<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Account;

use Idno\Entities\User;

/**
 * What the follow bookmarklet asks the site: to fetch a page a member typed the address of, to read the people it describes, and to find, make and follow
 * a person. `Idno\Legacy\LegacyFollows` answers over the legacy session, finders and entities; the service that serves the page (`FollowPages`) never
 * names it.
 *
 * Facts and writes only: which address may be followed, what is offered when a page describes nobody, and what is said are the service's.
 */
interface Follows
{
    /**
     * The body of a page, fetched through the REMOTE client (the address is a member's: private and reserved addresses are refused on every hop). Null
     * when nothing came back (the address cannot be reached or refused, or the page is empty).
     */
    public function fetch(string $url): ?string;

    /**
     * The microformats items the page describes (`$url` is what relative addresses are read against). Null when the page cannot be read.
     *
     * @return list<array<string, mixed>>|null The microformats items found in the page, in page order; null when the page cannot be read
     */
    public function items(string $content, string $url): ?array;

    /** The person with the address (a member of this site by uuid or profile address, or a person followed before), or null. */
    public function known(string $address): ?User;

    /** Whether the address is on this site: a person of this site is never made from an address. */
    public function isOnThisSite(string $address): bool;

    /** Makes and stores a person of another site. Null when it could not be stored. */
    public function createRemote(string $address, string $name, string $nickname, string $email): ?User;

    /** Makes the member follow the person, and stores the member. */
    public function follow(User $member, User $person): FollowOutcome;

    /** The name the person is shown by. */
    public function nameOf(User $person): string;
}
