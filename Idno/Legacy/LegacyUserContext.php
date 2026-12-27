<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Session;
use Idno\Entities\User;
use Idno\Queue\UserContext;

/**
 * The queue's UserContext over the legacy session: it logs the user on (Session::logUserOn(), which
 * triggers the logon events) and, whatever the work does, logs off afterwards (Session::logUserOff(),
 * which the legacy queue also called after every event, for events run as nobody too). A user a listener held
 * statelessly (Session::authenticateStatelessly()) is forgotten before and after each message.
 */
final class LegacyUserContext implements UserContext
{
    /** Takes the legacy session that signs members on and off. */
    public function __construct(private readonly Session $session)
    {
    }

    /**
     * Runs the work as the member with this id, signed in for the duration, and signs them out afterwards. With no id the work runs as nobody. When the member is
     * closed, banned or deleted the event is dropped with a warning and null is returned. Throws a `\RuntimeException` when the member cannot be signed in.
     */
    public function runAs(?string $id, callable $work): mixed
    {
        // What an earlier message authenticated statelessly must not shadow the user this one runs as.
        $this->session->resetStatelessAuthentication();
        try {
            if ($id !== null && $id !== '') {
                // Read fresh, never from the entity cache: a worker lives long, and a user deleted since an
                // earlier event cached them must not pass. A user the session will not log on (a blocked
                // address) is no user either: the event must not run as nobody instead.
                $user = User::getByID($id);
                if (($user instanceof User && ($user->isClosed() || $user->isBanned())) || (!$user instanceof User && \Idno\Core\AccountRegistry::isDeletedAccount($id))) {
                    // Queued as an account that has since been closed, banned or deleted: nothing is done as it (nothing is announced for a closed actor), and
                    // the event is dropped, not failed: one line says so
                    \Idno\Core\Idno::site()->logging()->warning('An event queued as an account that was closed, banned or deleted was dropped.');

                    return null;
                }
                if (!$user instanceof User || !$this->session->logUserOn($user)) {
                    throw new \RuntimeException('Invalid user (' . \Idno\Http\Page\LogText::clean((string) $id, 100) . ') given for runAsContext, aborting');
                }
            } else {
                $this->ensureNobodyLoggedOn();
            }

            return $work();
        } finally {
            $this->session->resetStatelessAuthentication();
            $this->session->logUserOff();
        }
    }

    /**
     * Signs out any member (session or stateless) left over from an earlier message.
     */
    public function ensureNobodyLoggedOn(): void
    {
        // Neither a session user nor a stateless one (a listener may have authenticated one) stays for the next message.
        $this->session->resetStatelessAuthentication();
        if ($this->session->currentUser() !== false) {
            $this->session->logUserOff();
        }
    }
}
