<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Entities\User;
use IdnoPlugins\IndiePub\Pages\IndieAuth\Token;

/**
 * The apps a member has authorised to post for them: the access tokens kept on the member, each with the app (`client_id`) and return address it was issued
 * for, its scope and the time it was issued.
 */
final class Authorisations
{
    /**
     * What the member has authorised, by token. A token is a credential: only the page that lists it for the member may print it.
     *
     * @return array<int|string, mixed>
     */
    public function tokensOf(User $member): array
    {
        $tokens = $member->indieauth_tokens;

        return empty($tokens) ? [] : (array) $tokens;
    }

    /**
     * Gives an app an access token for the member's account, as a member does by hand.
     */
    public function add(User $member, string $clientId, string $redirectUri): void
    {
        Token::issueToken($member, [
            'me' => '',
            'redirect_uri' => $redirectUri,
            'scope' => 'create media',
            'client_id' => $clientId,
        ]);
    }

    /**
     * Takes away one of the member's tokens. Nothing else is touched: a token the member does not hold (another member's included) is not revoked.
     *
     * @return bool whether the member held the token
     */
    public function revoke(User $member, string $token): bool
    {
        $tokens = $this->tokensOf($member);
        if ($token === '' || !isset($tokens[$token])) {
            return false;
        }
        unset($tokens[$token]);
        $member->indieauth_tokens = $tokens;
        $member->save();

        return true;
    }
}
