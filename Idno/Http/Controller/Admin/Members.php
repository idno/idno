<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * What the Users page and the user search ask the site: the legacy application implements it (`Idno\Legacy\LegacyMembers`), so the pages' service is built
 * and tested without it. Facts and the work on accounts, invitations and the list of blocked addresses; which action a request asks for, what it is
 * told and where it goes next are the service's.
 *
 * The two methods that make an invitation and send one again work on the entities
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
     * @return array<string, mixed> The template variables named above, keyed by name
     */
    public function listing(int $limit, int $offset, int $reservedOffset): array;

    /** Gives the member administration rights. The member's name, or null when no member has the record id (a public id names nobody). */
    public function grantAdmin(string $id): ?string;

    /**
     * Takes the member's administration rights away, unless that is refused (the administrator's own, the last administrator's: the refusal's message is
     * left for the next page). The member's name, or null when there is no such member or it was refused.
     */
    public function revokeAdmin(string $id, string $byId): ?string;

    /** Deletes the member's account, under the same refusals. The member's name, or null when there is no such member, it was refused or it was not deleted. */
    public function delete(string $id, string $byId): ?string;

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

    /** Blocks every email address in the text. How many were blocked. */
    public function blockEmails(string $text): int;

    /** Unblocks every email address in the text. How many were unblocked. */
    public function unblockEmails(string $text): int;

    /**
     * One page of the members that match a search, in the order `$sort` (`created` or `name`) and `$order` (`asc` or `desc`) ask for, drawn as rows by
     * `$template`, and how many match.
     *
     * @return array{count: int, rendered: string} `count`: how many members match in all; `rendered`: the markup of the rows of the requested page
     */
    public function search(string $query, int $limit, int $offset, string $sort, string $order, string $template): array;
}
