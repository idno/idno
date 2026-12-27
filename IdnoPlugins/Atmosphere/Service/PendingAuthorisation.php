<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Core\Session;

/**
 * What the site keeps in the member's browser session between sending them to their server to approve the connection and their coming back:
 * the `state` it asked with, the PKCE verifier and the keys of the request. It is a secret of that one session, so it is never a variable of a
 * page, and it is used once: taking it removes it.
 */
final class PendingAuthorisation
{
    public const KEY = 'atmosphere_pending_auth';

    /**
     * Builds the store over the member's browser session.
     *
     * @param Session $session the session the pending authorisation is kept in
     */
    public function __construct(private readonly Session $session)
    {
    }

    /**
     * @param array<string, mixed> $authorisation what `ATProtoClient::startOAuthFlow()` returned
     */
    public function keep(array $authorisation): void
    {
        $this->session->set(self::KEY, $authorisation);
    }

    /**
     * What was kept, and nothing is kept after this; null when nothing was.
     *
     * @return array<string, mixed>|null the authorisation as `keep()` was given it; null when none was kept
     */
    public function take(): ?array
    {
        $kept = $this->session->get(self::KEY);
        $this->session->remove(self::KEY);

        return is_array($kept) ? $kept : null;
    }
}
