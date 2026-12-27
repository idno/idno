<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Entities\User;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Who handles what: an administrator may see and act on any case except one about themself (the member reported, or the author of the reported post or
 * comment). Such a case is not shown, counted or mailed to them, even when they are the site's only administrator: it stays unhandled until another
 * administrator is there, so the promise made to the reporter, that the person reported is not told who reported them, always holds.
 */
#[Autoconfigure(public: true)]
final class Handling
{
    /**
     * Whether this administrator may see and act on this case. They may not when they are banned or closed, nor when the case is about themselves.
     */
    public function canHandle(User $admin, ModerationCase $case): bool
    {
        // (an account that is closed is being deleted: nobody can sign in to it)
        if (empty($admin->admin) || $admin->isBanned() || $admin->isClosed()) {
            return false;
        }

        return empty($case->subject_uuid) || (string) $case->subject_uuid !== (string) $admin->getID();
    }

    /**
     * The administrators who handle a case
     *
     * @param ModerationCase $case The case to be handled
     *
     * @return list<User> The administrators who may handle it, up to 1000 of them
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

    /** May this administrator look into a member's moderation record? Not their own. */
    public function canSeeMember(User $admin, User $member): bool
    {
        return (string) $member->getID() !== (string) $admin->getID();
    }
}
