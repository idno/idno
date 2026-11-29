<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Account;

use Idno\Entities\User;

/**
 * What the account settings page asks the site: who is signed in, what the account holds now, whether a password is the account's, whether an address
 * or a password may be taken, and the writing of the account. `Idno\Legacy\LegacyMemberSettings` answers over the legacy session and entities; the
 * service that serves the page (`AccountPages`) never names it.
 *
 * Facts and writes only: which change is made, in which order, and what is said about it are the service's. No method returns a password or a hash; the
 * one that returns a credential, the API key, is named for the one page that prints it.
 */
interface MemberSettings
{
    /** The member who is signed in. */
    public function currentMember(): User;

    /** What identifies the account to the sign-in throttle. */
    public function accountId(User $member): string;

    /** The account's email address as it is stored. */
    public function emailOf(User $member): string;

    /** The account's handle as it is stored. */
    public function handleOf(User $member): string;

    /** Whether the password is the account's current one. */
    public function checkPassword(User $member, #[\SensitiveParameter] string $password): bool;

    /** Whether a member already has the address. */
    public function emailTaken(string $email): bool;

    /** Whether the site would take the handle for an account: letters and numbers only, nobody else's, not one reserved for a deleted account. */
    public function handleIsUsable(string $handle): bool;

    /** Whether the site accepts the password for a new one. */
    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool;

    /**
     * Sets what is not empty on the account (the name, the handle, the email address, the password, which ends the account's other sessions) and the
     * time zone, whatever it is. Nothing is stored until `save()`.
     */
    public function apply(User $member, string $name, string $handle, string $email, #[\SensitiveParameter] string $password, string $timezone): void;

    /**
     * The member's API key, made and stored when there is none (a closed account has none: ''). A credential: only the tools page's script is given it,
     * and it is never a variable of a page.
     */
    public function apiKeyForToolsPage(User $member): string;

    /** Replaces the member's API key with a new, random one (stored). */
    public function revokeApiKey(User $member): void;

    /** Stores the account. Whether it was stored. */
    public function save(User $member): bool;
}
