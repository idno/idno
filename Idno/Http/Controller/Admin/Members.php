<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * What the Users page and the user search ask the site: the legacy application implements it (`Idno\Legacy\LegacyMembers`), so the pages' service is built
 * and tested without it. Facts and the work on accounts, invitations and the list of blocked addresses; which action a request asks for, what it is
 * told and where it goes next are the service's.
 *
 * The three methods that make an invitation, send one again and add a member are the legacy page's own, moved as they were: they work on the entities
 * and say what happened as they go, and every name, address and error they print is escaped where it is added. They return nothing.
 */
interface Members
{
    /** How many usernames kept back for deleted accounts the page lists at a time. */
    public const RESERVED_PER_PAGE = 25;

    /** The role an invitation that makes an administrator is asked for with. */
    public const ROLE_ADMIN = 'admin';

    /** The role of any other invitation. */
    public const ROLE_MEMBER = 'member';

    /**
     * What the page lists, as its template's variables: `items` (a page of the site's members), `invitations`, `mail_configured`, `invitation_days`,
     * `invitation_batch`, `count`, `items_per_page`, `reserved_handles` (each `handle` and `at`), `reserved_total`, `reserved_offset` and `reserved_per_page`.
     *
     * @return array<string, mixed>
     */
    public function listing(int $limit, int $offset, int $reservedOffset): array;

    /** The uuid of the member who is signed in, '' for none. */
    public function currentMemberUuid(): string;

    /** Gives the member administration rights. The member's name, or null when no member has the uuid. */
    public function grantAdmin(string $uuid): ?string;

    /**
     * Takes the member's administration rights away, unless that is refused (the administrator's own, the last administrator's: the refusal's message is
     * left for the next page). The member's name, or null when there is no such member or it was refused.
     */
    public function revokeAdmin(string $uuid, string $byUuid): ?string;

    /** Deletes the member's account, under the same refusals. The member's name, or null when there is no such member, it was refused or it was not deleted. */
    public function delete(string $uuid, string $byUuid): ?string;

    /** Lets the username of a deleted account be registered again. Whether it was kept back and is now released. */
    public function releaseHandle(string $handle): bool;

    /** Withdraws the invitation. The address it was for, or null when there is no such invitation or it was not deleted. */
    public function withdrawInvitation(string $id): ?string;

    /** Sends an invitation again (nothing for an id that is no invitation), and says how it went. */
    public function resendInvitation(string $id): void;

    /**
     * Invites the addresses typed into the invite form, as members or as administrators (`ROLE_ADMIN` needs `$confirmed`), and says how it went.
     */
    public function invite(string $addresses, string $role, bool $confirmed): void;

    /**
     * Adds a member by hand, and says how it went.
     *
     * @param array{name: string, handle: string, email: string, password1: string, password2: string} $fields
     */
    public function addUser(array $fields): void;

    /** Blocks every email address in the text. How many were blocked. */
    public function blockEmails(string $text): int;

    /** Unblocks every email address in the text. How many were unblocked. */
    public function unblockEmails(string $text): int;

    /**
     * The members that match a search, drawn as rows by `$template`, and how many match.
     *
     * @return array{count: int, rendered: string}
     */
    public function search(string $query, int $limit, int $offset, string $sort, string $order, string $template): array;
}
