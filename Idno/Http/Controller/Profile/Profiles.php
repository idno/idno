<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Profile;

use Idno\Entities\User;
use Idno\Http\Page\PageContext;

/**
 * What the profile page asks the site: the account a handle names, the content types a friendly path lists, one page of the account's published posts,
 * how the account is titled and when it changed, and what saving the profile's edit form does. The legacy application implements it
 * (`Idno\Legacy\LegacyProfiles`), so the profile service is built and tested without it.
 */
interface Profiles
{
    /**
     * The account a handle names, null for none (an empty handle and a handle nobody has).
     *
     * @param string $handle The account's handle
     * @return User|null The account, or null when the handle is empty or nobody has it
     */
    public function byHandle(string $handle): ?User;

    /**
     * The content types a friendly path lists (`notes`, `articles/notes`, `all`: its parts, with the empty ones left out; `all` is every registered
     * content type and ends the list; a part that names no type adds none, so a path that names none is an empty list, which lists every type). Null,
     * for an address with no friendly path, is every registered content type: a profile lists everything the member has published.
     *
     * @param string|null $friendly The friendly path of the address (`notes`, `articles/notes`, `all`), or null when the address has none
     * @return array<int|string, mixed> the entity classes to list
     */
    public function typesFor(?string $friendly): array;

    /**
     * One page of the account's published posts of the types, newest first, `items_per_page` of them from `$offset` (what the viewer may not read is
     * left out), and the number of all of them.
     *
     * @param User $user The account whose posts are listed
     * @param array<int|string, mixed> $types the entity classes to list (see typesFor())
     * @param int $offset How many posts to skip from the newest, to start the page
     * @return array{items: array<int, \Idno\Common\Entity>|false, count: int} `items` is false when the database could not answer
     */
    public function stream(User $user, array $types, int $offset): array;

    /**
     * The kinds of post a profile can link to, one for each registered content type whose category the profile's address can name, in registration order.
     *
     * @return list<ProfileKind> The kinds, in registration order; empty when no content type qualifies
     */
    public function kinds(): array;

    /**
     * How many published posts of the classes the account has that the viewer may read: what the profile would list for them.
     *
     * @param User $user The account whose posts are counted
     * @param list<string> $classes the entity classes to count
     * @return int The number of published posts the viewer may read
     */
    public function countPosts(User $user, array $classes): int;

    /**
     * The title of the account's profile page.
     *
     * @param User $user The account
     * @return string The title of the account's profile page
     */
    public function title(User $user): string;

    /**
     * The site's title, which the profile's description names.
     *
     * @return string The site's title
     */
    public function siteTitle(): string;

    /**
     * When the account last changed, as a timestamp; 0 for one that has no date.
     *
     * @param User $user The account
     * @return int The Unix timestamp of the account's last change, or 0 when it has no date
     */
    public function updated(User $user): int;

    /**
     * The account's handle, the part its profile address ends in.
     *
     * @param User $user The account
     * @return string The account's handle
     */
    public function handle(User $user): string;

    /**
     * Saves what the request holds (the edit form's name, profile fields and picture) into the account, if the signed-in member may edit it: the account's
     * own member does, nobody else, and nothing is stored for anyone else. Whether it was saved.
     *
     * @param User $user The account to save the request's values into
     * @return bool True when the values were saved, false when the signed-in member may not edit the account or saving failed
     */
    public function saveFromInput(User $user): bool;

    /**
     * Whether the signed-in member may edit the account (`User::canEdit()`): the account's own member, nobody else.
     *
     * @param User $user The account
     * @return bool True when the signed-in member may edit the account, false when not
     */
    public function canEdit(User $user): bool;

    /**
     * The address of the account's profile.
     *
     * @param User $user The account
     * @return string The address of the account's profile
     */
    public function url(User $user): string;

    /**
     * Where a request that came from another page sends the person back: the page it came from when it is this site's, else the site's home page.
     *
     * @param PageContext $page The request being answered
     * @return string The address of the page the request came from when it is this site's, otherwise the site's home page
     */
    public function referrer(PageContext $page): string;

    /**
     * Closes the browser's session for the rest of the request, so that a request that waits on another server (a link icon being fetched) does not hold
     * the visitor's other requests.
     */
    public function releaseSession(): void;
}
