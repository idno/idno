<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Discovery\MentionCandidates;

/**
 * Adapts the @-mention picker to the legacy application: it lists the members a mention can name (at most 9999), hides closed and banned accounts
 * from everyone but an administrator, and lets listeners of the `search/mentions` event add to or change the list for the name typed.
 */
final class LegacyMentionCandidates implements MentionCandidates
{
    /**
     * The members a mention can name, each as `username`, `name` and `image`. The typed `$username` is passed to the `search/mentions` event, not used to filter here.
     */
    public function candidates(string $username): array
    {
        $results = [];
        $users = User::get([], [], 9999);
        if (!$users) {
            return $results;
        }
        // An account that is being deleted, or banned with its profile hidden, is missing to everyone but an administrator, as its profile is
        $administrator = Idno::site()->session()->isAdmin();
        $users = array_values(array_filter($users, static fn ($user): bool => $administrator || !($user instanceof User && ($user->isClosed() || $user->isHiddenByBan()))));
        Idno::site()->events()->triggerEvent('search/mentions', ['username' => $username], $users);
        foreach ($users as $user) {
            /* @var User $user */
            $results[] = [
                'username' => $user->getHandle(),
                'name' => $user->getTitle(),
                'image' => $user->getIcon(),
            ];
        }

        return $results;
    }
}
