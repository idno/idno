<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Entities\User;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;
use Idno\Templating\TemplateTranslation;
use Idno\Translation\TranslatedText;
use IdnoPlugins\IndiePub\Entities\RedeemedCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * IndieAuth authorization codes: what the member's approval gives an app, and what the app trades for the member's address (the authorization
 * endpoint) or for an access token (the token endpoint).
 *
 * A code is the id of the member who approved, a dot, and 256 random bits as 64 hexadecimal characters. It is kept in the member's own list of codes
 * (`indieauth_codes`) with the app, the return address, the scope and the PKCE challenge it was issued for, and the id names whose list to look in:
 * no other member's list is read. A code is good for ten minutes and for one redemption, right or wrong: it is spent before anything else about the
 * request is checked. Of two requests that redeem the same code at the same moment only one gets past the mark of its redemption
 * (`Entities\RedeemedCode`), whatever either read of the list.
 */
#[Autoconfigure(public: true)]
final class Codes
{
    /** How long a code can be redeemed for, in seconds: the IndieAuth specification allows ten minutes at most. */
    public const LIFETIME = 600;

    /** What a code nobody holds is answered with, whatever the reason (no such member, no such code, spent already). */
    public const UNRECOGNISED = 'unrecognized code.';

    private const MARK_PREFIX = 'urn:idno:indieauth-code:';

    /** Takes the record store the redeemed-code marks are written to, a logger and, optionally, the translator of messages shown to people. */
    public function __construct(
        private readonly RecordStore $records,
        private readonly LoggerInterface $logger,
        private readonly ?TemplateTranslation $translation = null,
    )
    {
    }

    /**
     * Issues a code to a member who approved an app's sign-in, and drops the member's expired codes. The code stands for the member's own address, which is made from
     * the member when the code is redeemed (a code issued by an earlier release holds an address too, which is never read).
     */
    public function issue(User $member, string $clientId, string $redirectUri, string $scope, string $state, ?string $challenge, ?string $method): string
    {
        $codes = $this->codesOf($member);
        foreach ($codes as $old => $details) {
            if ($this->hasExpired($details)) {
                unset($codes[$old]);
            }
        }
        $code = $member->getID() . '.' . bin2hex(random_bytes(32));
        $codes[$code] = [
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => $state,
            'client_id' => $clientId,
            'code_challenge' => $challenge,
            'code_challenge_method' => $method,
            'issued_at' => time(),
        ];
        $member->indieauth_codes = $codes;
        $member->save(true);

        return $code;
    }

    /**
     * Redeems a code: the grant it stood for, or why it was refused. The values are taken as the request sent them; anything but text matches nothing.
     */
    public function redeem(mixed $code, mixed $clientId, mixed $redirectUri, mixed $verifier = null): Grant|string
    {
        $member = $this->holderOf($code);
        if ($member === null) {
            return self::UNRECOGNISED;
        }
        $codes = $this->codesOf($member);
        $key = self::matchingKey($codes, (string) $code);
        if ($key === null) {
            return self::UNRECOGNISED;
        }
        $data = $codes[$key];

        // Spent whether or not the rest of the request is right; only the request that marks it redeemed goes on
        if (!$this->markRedeemed($member, (string) $code)) {
            return self::UNRECOGNISED;
        }
        $this->spend($member, (string) $code);

        if ($this->hasExpired($data)) {
            $this->logger->error('Auth code has expired');

            return 'authentication code has expired';
        }
        if (!self::sameString($data['redirect_uri'] ?? '', $redirectUri)) {
            $this->logger->error('Redirect url does not match the one the auth code was issued for');

            return 'redirect_uri does not match';
        }
        if (!self::sameString($data['client_id'] ?? '', $clientId)) {
            $this->logger->error('Client ID does not match the one the auth code was issued for');

            return 'client_id does not match';
        }
        $challenge = $data['code_challenge'] ?? '';
        if (!empty($challenge)) {
            if (!self::verifierMatchesChallenge($verifier, $challenge)) {
                $this->logger->error('Code verifier does not match the challenge the auth code was issued with');

                return 'code_verifier does not match';
            }
        } elseif ($verifier !== null && $verifier !== '') {
            // Nothing to check it against: the authorization request did not carry the challenge it should have
            $this->logger->error('Code verifier sent for an auth code that was issued without a challenge');

            return 'code_verifier sent, but the code was issued without a code_challenge';
        }

        return new Grant(
            (string) $member->getID(),
            (string) $clientId,
            (string) $redirectUri,
            is_scalar($data['scope'] ?? null) ? (string) $data['scope'] : '',
        );
    }

    /**
     * What is wrong with the PKCE parameters of an authorization request (RFC 7636), or null. PKCE is optional, so no challenge and no method is fine.
     * When a challenge is sent the method must be S256 and the challenge the base64url form of a SHA-256 hash, 43 characters: "plain" protects nothing.
     */
    public function challengeError(mixed $challenge, mixed $method): ?string
    {
        $noChallenge = $challenge === null || $challenge === '';
        $noMethod = $method === null || $method === '';
        if ($noChallenge && $noMethod) {
            return null;
        }
        if ($method !== 'S256') {
            return $this->say('code_challenge_method must be S256.');
        }
        if (!is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            return $this->say('code_challenge is not a valid S256 challenge.');
        }

        return null;
    }

    /**
     * The key of `$secrets` that equals `$candidate`, compared in constant time (every key is compared), or null. Codes and tokens are the keys of the
     * lists they are stored in.
     *
     * @param array<int|string, mixed> $secrets   The stored list whose keys are the codes or tokens.
     * @param string                   $candidate The code or token a request presented.
     *
     * @return string|int|null The matching key (an integer for an all-digit one), or null when none matches or the candidate is empty.
     */
    public static function matchingKey(array $secrets, string $candidate): string|int|null
    {
        if ($candidate === '') {
            return null;
        }
        $match = null;
        foreach (array_keys($secrets) as $key) {
            // PHP turns an all-digit key into an integer, hence the cast
            if (hash_equals((string) $key, $candidate)) {
                $match = $key;
            }
        }

        return $match;
    }

    /**
     * The open account a code names, or null: the code is text, it has an id before its first dot, and that id is a member's.
     */
    private function holderOf(mixed $code): ?User
    {
        if (!is_string($code)) {
            return null;
        }
        $dot = strpos($code, '.');
        if ($dot === false || $dot === 0) {
            return null;
        }
        $member = User::getByID(substr($code, 0, $dot));
        if (!$member instanceof User || $member->isClosed() || $member->isBanned()) {
            return null;
        }

        return $member;
    }

    /**
     * The member's stored list of issued codes.
     *
     * @return array<int|string, mixed> The list, keyed by code; empty when the member has none.
     */
    private function codesOf(User $member): array
    {
        $codes = $member->indieauth_codes;

        return is_array($codes) ? $codes : [];
    }

    /**
     * Writes the mark that a code was redeemed. The mark's uuid is made from the code's hash and the database keeps a uuid once, so this is true for
     * one request only, however many redeem the code at once.
     */
    private function markRedeemed(User $member, string $code): bool
    {
        $memberId = (string) $member->getID();

        return $this->records->save('entities', [
            'entity_subtype' => RedeemedCode::class,
            'uuid' => self::MARK_PREFIX . hash('sha256', $code),
            'owner' => $memberId,
            'access' => $memberId,
            'created' => time(),
        ]) !== false;
    }

    /**
     * Takes the code and every expired one out of the member's list, and removes the marks of codes that can no longer be redeemed anyway.
     */
    private function spend(User $member, string $code): void
    {
        $codes = $this->codesOf($member);
        $used = self::matchingKey($codes, $code);
        if ($used !== null) {
            unset($codes[$used]);
        }
        foreach ($codes as $other => $data) {
            if ($this->hasExpired($data)) {
                unset($codes[$other]);
            }
        }
        $member->indieauth_codes = $codes;
        $member->save(true);

        $marks = $this->records->find('entities', Criteria::fromLegacyArray(['entity_subtype' => RedeemedCode::class, 'owner' => (string) $member->getID()]), 100, 0);
        foreach ($marks as $mark) {
            if ((int) ($mark['created'] ?? 0) < time() - self::LIFETIME && isset($mark['_id'])) {
                $this->records->delete('entities', (string) $mark['_id']);
            }
        }
    }

    /**
     * Whether a stored code is past its lifetime. A code with no issue time counts as expired.
     */
    private function hasExpired(mixed $data): bool
    {
        if (!is_array($data) || empty($data['issued_at'])) {
            return true;
        }

        return (time() - (int) $data['issued_at']) > self::LIFETIME;
    }

    /**
     * Whether a code_verifier is the one a code's challenge was made from.
     */
    private static function verifierMatchesChallenge(mixed $verifier, mixed $challenge): bool
    {
        if (!is_string($verifier) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
            return false;
        }
        $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return is_string($challenge) && hash_equals($challenge, $expected);
    }

    /**
     * Two request values compared as text, in constant time; anything but a scalar or null matches nothing.
     */
    private static function sameString(mixed $known, mixed $given): bool
    {
        if ((!is_scalar($known) && $known !== null) || (!is_scalar($given) && $given !== null)) {
            return false;
        }

        return hash_equals((string) $known, (string) $given);
    }

    /**
     * A reason is drawn on a page for the member (never sent to an app), so it is in the page's language.
     */
    private function say(#[TranslatedText] string $text): string
    {
        return $this->translation?->translate($text) ?? $text;
    }
}
