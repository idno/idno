<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Core\UrlValidator;
use Idno\Entities\User;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Main;

/**
 * A member's connection to their AT Protocol account: starting the approval at their own server, finishing it when the browser comes back, and
 * ending it.
 */
final class Connection
{
    public const CONNECTED = 'connected';

    /** No approval was waiting for this browser (it was never started, or was used, or the session ended) */
    public const EXPIRED = 'expired';

    /** The `state` the browser came back with is not the one it left with: the request did not start here */
    public const WRONG_STATE = 'wrong state';

    /**
     * Builds the service with the approval kept in the session and the list of records still to be taken off a member's account.
     */
    public function __construct(private readonly PendingAuthorisation $pending, private readonly PendingRemovals $removals)
    {
    }

    /**
     * Starts the approval for a handle and keeps what the return needs in the session.
     *
     * @return string the address of the member's own server to send the browser to (an http or https address)
     *
     * @throws \Exception when the handle cannot be resolved or the server refuses
     */
    public function begin(string $handle): string
    {
        $authorisation = ATProtoClient::startOAuthFlow($handle);
        $address = UrlValidator::httpUrl((string) ($authorisation['url'] ?? ''));
        if ($address === '') {
            throw new \Idno\Exceptions\TechnicalException('The authorization server gave no address to send the browser to');
        }
        $this->pending->keep($authorisation);

        return $address;
    }

    /**
     * Gives up an approval that was started, when the browser comes back with the `state` it left with (the member said no at their server).
     * A return that does not carry it did not start here, and leaves what is waiting as it is.
     *
     * @return bool whether the approval was the one that was waiting and is now given up
     */
    public function abandon(string $state): bool
    {
        $pending = $this->pending->take();
        if ($pending === null) {
            return false;
        }
        if (!is_string($pending['state'] ?? null) || !hash_equals($pending['state'], $state)) {
            $this->pending->keep($pending);

            return false;
        }

        return true;
    }

    /**
     * Finishes the approval: checks the `state`, exchanges the code for tokens and keeps them on the member. Any failure the member's earlier
     * connection had reported is over.
     *
     * @return array{outcome: string, did: string} the outcome (one of the constants) and, when connected, the member's identity
     *
     * @throws \Exception when the exchange fails
     */
    public function complete(User $member, string $code, string $state): array
    {
        $pending = $this->pending->take();
        if ($pending === null) {
            return ['outcome' => self::EXPIRED, 'did' => ''];
        }
        if (!is_string($pending['state'] ?? null) || !hash_equals($pending['state'], $state)) {
            return ['outcome' => self::WRONG_STATE, 'did' => ''];
        }

        $session = ATProtoClient::completeOAuthFlow($code, $pending);
        // The exchange took a while: the member is read again, and only the connection is written onto them. One who was banned or closed meanwhile is
        // not connected, and is not changed.
        if (!Main::storeConnection($member, $session)) {
            return ['outcome' => self::EXPIRED, 'did' => ''];
        }

        return ['outcome' => self::CONNECTED, 'did' => (string) ($session['did'] ?? '')];
    }

    /**
     * Ends the connection. Records the member's posts left on their account that it would not take away earlier are tried once more first, while the
     * connection still lets them be.
     *
     * @return int how many records could not be removed and stay on the account: with the connection gone nothing here can remove them
     */
    public function disconnect(User $member): int
    {
        $remaining = 0;
        if (Main::isUserConnected($member) && PendingRemovals::count($member) > 0) {
            try {
                $remaining = $this->removals->drain($member, new ATProtoClient(Main::getATProtoSessionForUser($member)), true);
            } catch (\Throwable) {
                $remaining = PendingRemovals::count($member);
            }
        }
        Main::storeConnection($member, []);

        return $remaining;
    }
}
