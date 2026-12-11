<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

/**
 * What a redeemed authorization code stood for: the member who approved the sign-in (by record id), the app and the return address the code was issued for,
 * and the scope the member approved (empty for a sign-in that asks for no access). The member's own address (`me`) is made from the member when an answer
 * is given (`User::getIndieAuthURL()`), so it is the one the site has then, never one stored with a code or a token.
 *
 */
final class Grant
{
    public function __construct(
        public readonly string $userId,
        public readonly string $clientId,
        public readonly string $redirectUri,
        public readonly string $scope,
    )
    {
    }
}
