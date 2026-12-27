<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Core\Config;
use Idno\Entities\User;
use IdnoPlugins\Atmosphere\Main;

/**
 * Whose AT Protocol identity owns the site's publication (`/.well-known/site.standard.publication`): the first administrator who has connected an
 * account, else the first member who has. Only a connected member who can still sign in: not one who is banned, and not one whose account is
 * closed (being deleted). A private site tells no other server who its members are.
 */
final class Publication
{
    /** Takes the site's configuration, which says whether the site is public. */
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * The `at://` address of the publication record, or null when the site names none (it is private, or nobody has connected).
     */
    public function address(): ?string
    {
        if (!$this->config->isPublicSite()) {
            return null;
        }

        $did = $this->firstDid(User::get(['admin' => true], [], 100, 0)) ?? $this->firstDid(User::get([], [], 100, 0));

        return $did === null ? null : 'at://' . $did . '/site.standard.publication/self';
    }

    /**
     * The DID of the first member in the list who may speak for the site, or null when none may.
     *
     * @param mixed $users what `User::get()` returned
     */
    private function firstDid(mixed $users): ?string
    {
        foreach (is_array($users) ? $users : [] as $user) {
            if ($user instanceof User && self::canSpeakForSite($user)) {
                $did = Main::getATProtoSessionForUser($user)['did'] ?? '';
                if (is_string($did) && $did !== '') {
                    return $did;
                }
            }
        }

        return null;
    }

    /** Whether the member's connected AT Protocol account may stand for the site: connected, and neither banned nor closed. */
    private static function canSpeakForSite(User $user): bool
    {
        return !$user->isBanned() && !$user->isClosed() && Main::isUserConnected($user);
    }
}
