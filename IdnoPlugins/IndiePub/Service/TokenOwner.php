<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Entities\User;

/**
 * The member an access token was issued to, as their own list of tokens confirms it: the member, the app and the scope, and the entry of the list as it
 * is stored (what the token endpoint describes to an app that asks about its token).
 */
final class TokenOwner
{
    /**
     * Holds the member, the app, the scope and the stored entry of the token.
     *
     * @param array<string, mixed> $stored The token's entry in the member's list of tokens, as it is stored.
     */
    public function __construct(
        public readonly User $user,
        public readonly string $clientId,
        public readonly string $scope,
        public readonly array $stored,
    )
    {
    }
}
