<?php

declare(strict_types=1);

namespace Idno\Security;

use Symfony\Component\Security\Csrf\Exception\TokenNotFoundException;
use Symfony\Component\Security\Csrf\TokenStorage\ClearableTokenStorageInterface;
use Symfony\Component\Security\Csrf\TokenStorage\NativeSessionTokenStorage;

/**
 * Where the CSRF token manager keeps the form token: in PHP's session, when one is active, through Symfony's
 * NativeSessionTokenStorage (which works directly on `$_SESSION`; the legacy application owns the session, so Symfony
 * needs neither a session of its own nor a request stack). That class's whole job is the native session, and so is
 * this one's: it asks PHP only whether a session is active (`session_status()`), never reads a superglobal itself.
 *
 * Forms are also drawn where no session is active: the console, the queue worker (the archive export draws entities
 * with action links) and a test in-process. NativeSessionTokenStorage would start a session there, which sends headers
 * and writes a session nobody asked for. This storage never starts one: with none active the token lives in this
 * object, so a process draws one token for as long as it lives, and nothing is written or sent.
 *
 * A web page draws its shell after the session is closed (`session_write_close()` before output) but `$_SESSION` is
 * still there to read: a token the session holds is read from it, so what such a page prints is the session's token.
 * (Nothing can be stored in a closed session: the session makes its token at its first request, see Session::init().)
 */
final class SessionTokenStorage implements ClearableTokenStorageInterface
{
    private readonly NativeSessionTokenStorage $session;

    /** @var array<string, string> */
    private array $process = [];

    /** Builds the storage; it needs nothing, and starts no session. */
    public function __construct()
    {
        $this->session = new NativeSessionTokenStorage();
    }

    /**
     * The stored token.
     *
     * @throws TokenNotFoundException when none is stored under the id
     */
    public function getToken(string $tokenId): string
    {
        if ($this->active()) {
            return $this->session->getToken($tokenId);
        }
        $token = $this->closed($tokenId);
        if ($token === null) {
            throw new TokenNotFoundException('The CSRF token with ID ' . $tokenId . ' does not exist.');
        }

        return $token;
    }

    /**
     * Stores a token in the session when one is open, else in this process only.
     */
    public function setToken(string $tokenId, #[\SensitiveParameter] string $token): void
    {
        if ($this->active()) {
            $this->session->setToken($tokenId, $token);

            return;
        }
        $this->process[$tokenId] = $token;
    }

    /**
     * Whether a token is stored under the id, in the open session or, with none open, in the process or a closed session.
     */
    public function hasToken(string $tokenId): bool
    {
        return $this->active() ? $this->session->hasToken($tokenId) : $this->closed($tokenId) !== null;
    }

    /**
     * Forgets the token and returns what it was, or null when there was none.
     */
    public function removeToken(string $tokenId): ?string
    {
        if ($this->active()) {
            return $this->session->removeToken($tokenId);
        }
        $token = $this->closed($tokenId);
        unset($this->process[$tokenId]);

        return $token;
    }

    /**
     * Forgets every token, those of the open session and those of this process.
     */
    public function clear(): void
    {
        if ($this->active()) {
            $this->session->clear();
        }
        $this->process = [];
    }

    /**
     * The token held with no active session: the process's own, else the one a session that was closed still holds.
     */
    private function closed(string $tokenId): ?string
    {
        $held = $this->process[$tokenId] ?? $_SESSION[NativeSessionTokenStorage::SESSION_NAMESPACE][$tokenId] ?? null;

        return is_string($held) ? $held : null;
    }

    /**
     * Whether PHP's session is open now.
     */
    private function active(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }
}
