<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Account\MemberSettings;

/**
 * What the account settings page asks the site, over the legacy session and entities: what `Idno\Pages\Account\Settings` asked, moved here unchanged. Facts
 * and writes; the rules are the service's.
 */
final class LegacyMemberSettings implements MemberSettings
{
    public function currentMember(): User
    {
        $member = Idno::site()->session()->currentUser();
        if (!$member instanceof User) {
            throw new \LogicException('The account settings are only served to a signed-in member.');
        }

        return $member;
    }

    public function accountId(User $member): string
    {
        return (string) $member->getUUID();
    }

    public function emailOf(User $member): string
    {
        return (string) $member->email;
    }

    public function handleOf(User $member): string
    {
        return (string) $member->getHandle();
    }

    public function checkPassword(User $member, #[\SensitiveParameter] string $password): bool
    {
        return (bool) $member->checkPassword($password);
    }

    public function emailTaken(string $email): bool
    {
        return (bool) User::getByEmail($email);
    }

    public function handleIsUsable(string $handle): bool
    {
        $handle = strtolower(trim($handle));

        return $handle !== '' && ctype_alnum($handle) && !User::getByHandle($handle) && !\Idno\Core\AccountRegistry::handleIsReserved($handle);
    }

    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool
    {
        return (bool) User::checkNewPasswordStrength($password);
    }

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

    public function apiKeyForToolsPage(User $member): string
    {
        return (string) $member->getAPIkey();
    }

    public function revokeApiKey(User $member): void
    {
        $member->apikey = null;
        $member->getAPIkey();
    }

    public function save(User $member): bool
    {
        return (bool) $member->save();
    }
}
