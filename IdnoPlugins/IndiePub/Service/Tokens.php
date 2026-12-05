<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Config\SiteSettings;
use Idno\Entities\User;
use Idno\Exceptions\TechnicalException;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;
use IdnoPlugins\IndiePub\Entities\IssuedToken;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * IndieAuth access tokens: what an app holds to post for a member (the Micropub endpoint), and what the token endpoint describes.
 *
 * A token is 256 random bits as 64 hexadecimal characters (versions before 1.0 issued 32), kept in the member's own list (`indieauth_tokens`) with the
 * app, the return address and the scope. That list is the truth. An index (`Entities\IssuedToken`, one entry per token: the SHA-256 of the token and the
 * member's uuid) says whose list to read, so that no request reads every member; a token is believed only when the list of the member its entry names
 * holds it (compared in constant time), and an entry that list does not confirm, or whose member is gone or closed, is deleted when it is found.
 *
 * Tokens issued before the index existed are in no entry: the first token nobody's entry names makes one pass over the members, which indexes every token
 * of every open account and records in the site's settings that it was done.
 */
#[Autoconfigure(public: true)]
final class Tokens
{
    /** The site setting that records that the tokens issued before the index have been indexed. */
    public const INDEXED_SETTING = 'indiepub_tokens_indexed';

    /** How many members the pass that indexes earlier tokens reads at a time. */
    private const PAGE = 50;

    public function __construct(
        private readonly RecordStore $records,
        private readonly SiteSettings $settings,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * Issues a token to the member for what a code granted (or what the member gave an app by hand), and returns it. The index entry is written first:
     * a token the member's list holds can always be found.
     *
     * @throws TechnicalException when the token could not be stored (nothing of it is kept)
     */
    public function issue(User $member, Grant $grant): string
    {
        $token = bin2hex(random_bytes(32));
        $entry = $this->index($member, $token, $grant->clientId, $grant->scope);
        if ($entry === null) {
            throw new TechnicalException('An access token could not be added to the index of tokens.');
        }

        $tokens = $this->tokensOf($member);
        $tokens[$token] = [
            'me' => $grant->me,
            'redirect_uri' => $grant->redirectUri,
            'scope' => $grant->scope,
            'client_id' => $grant->clientId,
            'issued_at' => time(),
        ];
        $member->indieauth_tokens = $tokens;
        if (!$member->save(true)) {
            $this->records->delete('entities', $entry);
            throw new TechnicalException('An access token could not be saved with its member.');
        }

        return $token;
    }

    /**
     * The open account whose list holds the token, or null.
     */
    public function ownerOf(string $token): ?TokenOwner
    {
        if ($token === '') {
            return null;
        }
        $entries = $this->entriesOf($token);
        if ($entries === [] && !$this->earlierTokensIndexed()) {
            $this->indexEarlierTokens();
            $entries = $this->entriesOf($token);
        }

        $owner = null;
        foreach ($entries as $entry) {
            $confirmed = $owner === null ? $this->confirm($entry, $token) : null;
            if ($confirmed !== null) {
                $owner = $confirmed;
            } elseif ($owner === null || !$this->sameMember($entry, $owner)) {
                // Whose list does not hold the token (revoked by a page that knows nothing of the index, closed, gone, or an entry nobody wrote here)
                $this->forget($entry);
            }
        }

        return $owner;
    }

    /**
     * The first administrator that is not being deleted, when the key is that administrator's API key (a closed account has no key); otherwise null.
     */
    public function administratorForApiKey(string $key): ?User
    {
        if ($key === '') {
            return null;
        }
        foreach ((array) User::get(['admin' => true], [], 20) as $candidate) {
            if ($candidate instanceof User && !$candidate->isClosed()) {
                return hash_equals((string) $candidate->getAPIkey(), $key) ? $candidate : null;
            }
        }

        return null;
    }

    /**
     * Takes one of the member's tokens away, at once: out of the member's list and out of the index. A token the member does not hold (another
     * member's included) is not touched.
     *
     * @return bool whether the member held the token
     */
    public function revoke(User $member, string $token): bool
    {
        $tokens = $this->tokensOf($member);
        $key = Codes::matchingKey($tokens, $token);
        if ($key === null) {
            return false;
        }
        unset($tokens[$key]);
        $member->indieauth_tokens = $tokens;
        $member->save(true);
        foreach ($this->entriesOf($token) as $entry) {
            if (($entry['user_uuid'] ?? null) === $member->getUUID()) {
                $this->forget($entry);
            }
        }

        return true;
    }

    /**
     * Writes the index entry of a token; its id, or null when it was refused.
     */
    private function index(User $member, string $token, string $clientId, string $scope): ?string
    {
        $uuid = (string) $member->getUUID();
        $id = $this->records->save('entities', [
            'entity_subtype' => IssuedToken::class,
            'key_hash' => hash('sha256', $token),
            'user_uuid' => $uuid,
            'client_id' => $clientId,
            'scope' => $scope,
            'owner' => $uuid,
            'access' => $uuid,
            'created' => time(),
        ]);

        return $id === false ? null : $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entriesOf(string $token): array
    {
        return $this->records->find('entities', Criteria::fromLegacyArray(['entity_subtype' => IssuedToken::class, 'key_hash' => hash('sha256', $token)]), 10, 0);
    }

    /**
     * The owner an entry names, when that member is open and their list holds the token; otherwise null.
     *
     * @param array<string, mixed> $entry
     */
    private function confirm(array $entry, string $token): ?TokenOwner
    {
        $uuid = $entry['user_uuid'] ?? null;
        if (!is_string($uuid) || $uuid === '') {
            return null;
        }
        $member = User::getByUUID($uuid, false);
        if (!$member instanceof User || $member->isClosed()) {
            return null;
        }
        $tokens = $this->tokensOf($member);
        $key = Codes::matchingKey($tokens, $token);
        if ($key === null) {
            return null;
        }
        $stored = is_array($tokens[$key]) ? $tokens[$key] : [];

        return new TokenOwner(
            $member,
            is_scalar($stored['client_id'] ?? null) ? (string) $stored['client_id'] : '',
            is_scalar($stored['scope'] ?? null) ? (string) $stored['scope'] : '',
            $stored,
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function sameMember(array $entry, TokenOwner $owner): bool
    {
        return ($entry['user_uuid'] ?? null) === $owner->user->getUUID();
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function forget(array $entry): void
    {
        if (isset($entry['_id']) && is_string($entry['_id'])) {
            $this->records->delete('entities', $entry['_id']);
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private function tokensOf(User $member): array
    {
        $tokens = $member->indieauth_tokens;

        return is_array($tokens) ? $tokens : [];
    }

    private function earlierTokensIndexed(): bool
    {
        return (bool) $this->settings->get(self::INDEXED_SETTING, false);
    }

    /**
     * Indexes every token of every open account that has no entry yet, then records that it was done. Safe to run twice (at once, too): a token that
     * has an entry gets no other.
     */
    private function indexEarlierTokens(): void
    {
        $indexed = 0;
        for ($offset = 0; ; $offset += self::PAGE) {
            $members = User::get([], [], self::PAGE, $offset);
            if (empty($members)) {
                break;
            }
            foreach ($members as $member) {
                if (!$member instanceof User || $member->isClosed()) {
                    continue;
                }
                foreach ($this->tokensOf($member) as $token => $data) {
                    $token = (string) $token;
                    if ($token === '' || $this->entriesOf($token) !== []) {
                        continue;
                    }
                    $data = is_array($data) ? $data : [];
                    if ($this->index($member, $token, is_scalar($data['client_id'] ?? null) ? (string) $data['client_id'] : '', is_scalar($data['scope'] ?? null) ? (string) $data['scope'] : '') !== null) {
                        $indexed++;
                    }
                }
            }
        }
        if (!$this->settings->isOverridden(self::INDEXED_SETTING)) {
            $this->settings->set(self::INDEXED_SETTING, true);
            $this->settings->save();
        }
        $this->logger->info('IndieAuth tokens issued before the index were indexed: ' . $indexed);
    }
}
