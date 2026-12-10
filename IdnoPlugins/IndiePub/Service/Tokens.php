<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Service;

use Idno\Entities\User;
use Idno\Exceptions\TechnicalException;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;
use IdnoPlugins\IndiePub\Entities\IssuedToken;
use IdnoPlugins\IndiePub\Entities\TokenIndexPass;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * IndieAuth access tokens: what an app holds to post for a member (the Micropub endpoint), and what the token endpoint describes.
 *
 * A token is 256 random bits as 64 hexadecimal characters (versions before 1.0 issued 32), kept in the member's own list (`indieauth_tokens`) with the
 * app, the return address and the scope. That list is the truth. An index (`Entities\IssuedToken`, one entry per token: the SHA-256 of the token and the
 * member's record id) says whose list to read, so that no request reads every member; a token is believed only when the list of the member its entry names
 * holds it (compared in constant time), and an entry that list does not confirm, or whose member is gone or closed, is deleted when it is found.
 *
 * Tokens issued before the index existed are in no entry: the first token nobody's entry names makes one pass over the members, which indexes every token
 * of every open account. Its state is one record (`Entities\TokenIndexPass`, a fixed uuid the database keeps once): only one request makes the pass,
 * the others answer "not found" meanwhile; the pass records how far it got after each page of members, so a pass whose request died is taken over
 * where it stopped once it has shown no sign of life for `STALE` seconds; and once it is done an unknown token costs one lookup.
 */
#[Autoconfigure(public: true)]
final class Tokens
{
    /** The uuid of the record of the pass over the tokens issued before the index. */
    public const PASS_UUID = 'urn:idno:indiepub:token-index-pass';

    /** How many members the pass that indexes earlier tokens reads at a time. */
    private const PAGE = 50;

    /** After how many seconds without a sign of life a pass is taken to have died, and is taken over. */
    private const STALE = 120;

    public function __construct(
        private readonly RecordStore $records,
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
        if ($entries === []) {
            $pass = $this->records->findByUuid('entities', self::PASS_UUID);
            if (empty($pass['done']) && $this->indexEarlierTokens($pass)) {
                $entries = $this->entriesOf($token);
            }
        }

        $owner = null;
        foreach ($entries as $entry) {
            if ($owner !== null) {
                if (!$this->sameMember($entry, $owner)) {
                    $this->forget($entry);
                }
                continue;
            }
            $confirmed = $this->confirm($entry, $token);
            if ($confirmed instanceof TokenOwner) {
                $owner = $confirmed;
            } elseif ($confirmed === false) {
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
            if ($member->refersTo(self::memberOf($entry))) {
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
            'user_id' => (string) $member->getID(),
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
     * The owner an entry names, when that member is open and their list holds the token; false when the entry is wrong (no such member, a closed one,
     * or a list that does not hold the token); null when the member's record is there but could not be read as an open member, so that nothing is
     * known and the entry is kept.
     *
     * @param array<string, mixed> $entry
     */
    private function confirm(array $entry, string $token): TokenOwner|false|null
    {
        $named = self::memberOf($entry);
        if (!is_string($named) || $named === '') {
            return false;
        }
        // Accepts the record's public id until stored references are ids (an entry made before the index named the member by public id).
        $member = User::getByUUID($named, false);
        if (!$member instanceof User) {
            $record = str_contains($named, '/') ? $this->records->findByUuid('entities', $named) : ($this->records->findById('entities', $named) ?? $this->records->findByUuid('entities', $named));

            return $record === null || \Idno\Core\AccountRegistry::isClosed($named) ? false : null;
        }
        if ($member->isClosed()) {
            return false;
        }
        $tokens = $this->tokensOf($member);
        $key = Codes::matchingKey($tokens, $token);
        if ($key === null) {
            return false;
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
        return $owner->user->refersTo(self::memberOf($entry));
    }

    /**
     * The member an entry names: by record id (`user_id`), or, for an entry written before members were named by id, by public id (`user_uuid`).
     *
     * @param array<string, mixed> $entry
     */
    private static function memberOf(array $entry): mixed
    {
        // Accepts the record's public id until stored references are ids.
        return $entry['user_id'] ?? $entry['user_uuid'] ?? null;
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

    /**
     * Makes (or takes over) the pass over the tokens stored before the index: every token of every open account that has no entry gets one. True when
     * this request made the pass, or the part of it that was left; false when another request is making it (it showed a sign of life less than `STALE`
     * seconds ago) or took it first.
     *
     * @param array<string, mixed>|null $pass the stored state of the pass, null when none was ever started
     */
    private function indexEarlierTokens(?array $pass): bool
    {
        $offset = 0;
        if ($pass !== null) {
            if ((int) ($pass['started'] ?? 0) > time() - self::STALE) {
                return false;
            }
            // A pass that died: of the requests that find it so, the one that removes its record takes it over, from where it stopped
            if (!isset($pass['_id']) || !$this->records->claim('entities', (string) $pass['_id'])) {
                return false;
            }
            $offset = max(0, (int) ($pass['offset'] ?? 0));
        }
        $record = ['entity_subtype' => TokenIndexPass::class, 'uuid' => self::PASS_UUID, 'owner' => '', 'created' => time(), 'done' => false, 'offset' => $offset, 'started' => time()];
        // The uuid is kept once: if another request started a pass meanwhile, this one makes none
        $id = $this->records->save('entities', $record);
        if ($id === false) {
            return false;
        }
        $record['_id'] = $id;

        $indexed = 0;
        for (; ; $offset += self::PAGE) {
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
            $record['offset'] = $offset + self::PAGE;
            $record['started'] = time();
            if ($this->records->save('entities', $record) === false) {
                $this->logger->warning('The progress of the pass that indexes earlier IndieAuth tokens could not be saved; another request will go on with it.');

                return true;
            }
        }
        $record['done'] = true;
        $record['started'] = time();
        if ($this->records->save('entities', $record) === false) {
            $this->logger->warning('The record that earlier IndieAuth tokens were indexed could not be saved; the pass will be made again.');
        }
        $this->logger->info('IndieAuth tokens issued before the index were indexed: ' . $indexed);

        return true;
    }
}
