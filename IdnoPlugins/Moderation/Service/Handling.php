<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Entities\User;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Who handles what: an administrator may see and act on a case unless it is about them, and unless nobody else could.
 */
#[Autoconfigure(public: true)]
final class Handling
{
    public function canHandle(User $admin, ModerationCase $case): bool
    {
        // (an account that is closed is being deleted: nobody can sign in to it)
        if (empty($admin->admin) || $admin->isBanned() || $admin->isClosed()) {
            return false;
        }
        if (empty($case->subject_uuid) || (string) $case->subject_uuid !== (string) $admin->getID()) {
            return true;
        }

        return User::countUnbannedAdmins() <= 1;
    }

    /**
     * The administrators who handle a case
     *
     * @return list<User>
     */
    public function adminsFor(ModerationCase $case): array
    {
        $admins = [];
        foreach (User::get(['admin' => true], [], 1000) ?: [] as $user) {
            if ($user instanceof User && $this->canHandle($user, $case)) {
                $admins[] = $user;
            }
        }

        return $admins;
    }

    /** May this administrator look into a member's moderation record? Not their own, unless they are the only administrator. */
    public function canSeeMember(User $admin, User $member): bool
    {
        return (string) $member->getID() !== (string) $admin->getID() || User::countUnbannedAdmins() <= 1;
    }
}
