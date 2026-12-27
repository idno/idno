<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Account\MemberSettings;

/**
 * Adapts the account settings page to the legacy session and user entities: it reads the member's details, checks a password, and applies and saves
 * their changes. It holds facts and writes only. The rules about what is acceptable are the service's.
 */
final class LegacyMemberSettings implements MemberSettings
{
    /**
     * The signed-in member. Throws a `\LogicException` when nobody is, since the page is served only to one.
     */
    public function currentMember(): User
    {
        $member = Idno::site()->session()->currentUser();
        if (!$member instanceof User) {
            throw new \LogicException('The account settings are only served to a signed-in member.');
        }

        return $member;
    }

    /**
     * The member's record id, as text.
     */
    public function accountId(User $member): string
    {
        return (string) $member->getID();
    }

    /**
     * The member's email address, as text (empty when there is none).
     */
    public function emailOf(User $member): string
    {
        return (string) $member->email;
    }

    /**
     * The member's username, as text.
     */
    public function handleOf(User $member): string
    {
        return (string) $member->getHandle();
    }

    /**
     * Whether the password is the member's current one.
     */
    public function checkPassword(User $member, #[\SensitiveParameter] string $password): bool
    {
        return (bool) $member->checkPassword($password);
    }

    /**
     * Whether an account already uses this email address.
     */
    public function emailTaken(string $email): bool
    {
        return (bool) User::getByEmail($email);
    }

    /**
     * Whether the username can be taken: letters and digits only, not empty, not used by another account and not reserved by the site.
     */
    public function handleIsUsable(string $handle): bool
    {
        $handle = strtolower(trim($handle));

        return $handle !== '' && ctype_alnum($handle) && !User::getByHandle($handle) && !\Idno\Core\AccountRegistry::handleIsReserved($handle);
    }

    /**
     * Whether the site accepts the password as a new one, by its strength rules.
     */
    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool
    {
        return (bool) User::checkNewPasswordStrength($password);
    }

    /**
     * Sets the member's details from the form: a name, username, email or password that is empty is left as it is. The time zone is always set. Nothing is saved until save() is called.
     */
    public function apply(User $member, string $name, string $handle, string $email, #[\SensitiveParameter] string $password, string $timezone): void
    {
        if ($name !== '') {
            $member->setTitle($name);
        }
        if ($handle !== '') {
            $member->setHandle($handle);
        }
        if ($email !== '') {
            $member->email = $email;
        }
        if ($password !== '') {
            $member->setPassword($password);
        }
        $member->timezone = $timezone;
    }

    /**
     * The member's API key, as text; one is made when there is none yet, and a closed account has none (empty).
     */
    public function apiKeyForToolsPage(User $member): string
    {
        return (string) $member->getAPIkey();
    }

    /**
     * Replaces the member's API key with a new one, so the old key stops working. The caller saves the member.
     */
    public function revokeApiKey(User $member): void
    {
        $member->apikey = null;
        $member->getAPIkey();
    }

    /**
     * Saves the member. False when the save fails.
     */
    public function save(User $member): bool
    {
        return (bool) $member->save();
    }
}
