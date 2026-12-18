<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Discovery\WebfingerDirectory;

/**
 * Adapts the WebFinger endpoint to the legacy application: it finds the member an `acct:` address names, and gives their aliases and the links that the
 * listeners of the `webfinger` event add. A private site describes no member, and neither does a closed or banned account.
 */
final class LegacyWebfingerDirectory implements WebfingerDirectory
{
    /**
     * The aliases and links for an `acct:handle@host` resource, or null when it names no member the site may describe.
     */
    public function find(string $resource): ?array
    {
        // A private site names no member to anybody
        if (!Idno::site()->config()->isPublicSite()) {
            return null;
        }
        if (substr($resource, 0, 5) !== 'acct:' || strlen($resource) <= 8) {
            return null;
        }
        $handle = str_replace('@' . Idno::site()->config()->host, '', substr($resource, 5));
        $user = User::getByHandle($handle);
        if (!$user instanceof User || $user->isClosed() || $user->isBanned()) {
            return null;
        }
        $links = Idno::site()->events()->triggerEvent('webfinger', ['object' => $user]);

        return [
            'aliases' => [$user->getURL(), $user->getActivityPubActorID()],
            'links' => is_array($links) ? $links : [],
        ];
    }
}
