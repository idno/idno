<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

/**
 * What a redeemed authorization code stood for: the member who approved the sign-in (by record id), their own address (`me`, never a value stored with the
 * code), the app and the return address the code was issued for, and the scope the member approved (empty for a sign-in that asks for no access).
 */
final class Grant
{
    public function __construct(
        public readonly string $userId,
        public readonly string $me,
        public readonly string $clientId,
        public readonly string $redirectUri,
        public readonly string $scope,
    )
    {
    }
}
