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

    /**
     * Keeps the record store the token index lives in and the logger.
     */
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
            if ($candidate instanceof User && !$candidate->isClosed() && !$candidate->isBanned()) {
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
        $memberId = (string) $member->getID();
        $id = $this->records->save('entities', [
            'entity_subtype' => IssuedToken::class,
            'key_hash' => hash('sha256', $token),
            'user_id' => $memberId,
            'client_id' => $clientId,
            'scope' => $scope,
            'owner' => $memberId,
            'access' => $memberId,
            'created' => time(),
        ]);

        return $id === false ? null : $id;
    }

    /**
     * The index entries stored for a token (found by the hash of the token), at most ten.
     *
     * @return list<array<string, mixed>> The stored entity records of the entries; empty when the token is not indexed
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
     * @param array<string, mixed> $entry The stored index entry; its `user_id` names the member
     */
    private function confirm(array $entry, string $token): TokenOwner|false|null
    {
        $named = self::memberOf($entry);
        if (!is_string($named) || $named === '') {
            return false;
        }
        $member = User::getByID($named);
        if (!$member instanceof User) {
            $record = $this->records->findById('entities', $named);

            return $record === null || \Idno\Core\AccountRegistry::isClosed($named) ? false : null;
        }
        if ($member->isClosed() || $member->isBanned()) {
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
     * Whether the entry names the member the owner is.
     *
     * @param array<string, mixed> $entry The stored index entry
     */
    private function sameMember(array $entry, TokenOwner $owner): bool
    {
        return $owner->user->refersTo(self::memberOf($entry));
    }

    /**
     * The member an entry names: by record id (`user_id`). An entry that has none names nobody.
     *
     * @param array<string, mixed> $entry The stored index entry
     */
    private static function memberOf(array $entry): mixed
    {
        return $entry['user_id'] ?? null;
    }

    /**
     * Deletes an index entry from the record store.
     *
     * @param array<string, mixed> $entry The stored index entry; one with no `_id` is left alone
     */
    private function forget(array $entry): void
    {
        if (isset($entry['_id']) && is_string($entry['_id'])) {
            $this->records->delete('entities', $entry['_id']);
        }
    }

    /**
     * The tokens the member has authorised, by token; empty when there are none.
     *
     * @return array<int|string, mixed> Each token's details (app, scope, time)
     */
    private function tokensOf(User $member): array
    {
        $tokens = $member->indieauth_tokens;

        return is_array($tokens) ? $tokens : [];
    }

    /**
     * The next page of members after the one the pass last read, newest first by `created` and then `_id`: the place is a member, not a count, so a member
     * removed meanwhile makes nobody else move up and be skipped.
     *
     * @param array{created: int, id: string}|null $after The `created` time and `_id` of the last member the previous page ended with; null for the first page
     *
     * @return list<User> Up to one page of members, newest first; empty when there are no more
     */
    private function membersAfter(?array $after): array
    {
        if ($after === null) {
            $found = User::get([], [], self::PAGE, 0);
        } else {
            $zone = date_default_timezone_get();
            // A `created` operand is a date read in PHP's time zone: UTC, which has no hour that happens twice.
            date_default_timezone_set('UTC');
            try {
                $time = gmdate('Y-m-d H:i:s', $after['created']);
                // The rest of the second the last member was made in (by `_id`, descending: the store's own order), then the seconds before it. Two queries,
                // because a search array cannot say "and" inside an "or".
                $found = User::get(['created' => $time, '_id' => ['$lt' => $after['id']]], [], self::PAGE, 0);
                $found = is_array($found) ? $found : [];
                if (count($found) < self::PAGE) {
                    $older = User::get(['created' => ['$lt' => $time]], [], self::PAGE - count($found), 0);
                    $found = array_merge($found, is_array($older) ? $older : []);
                }
            } finally {
                date_default_timezone_set($zone);
            }
        }

        return array_values(array_filter(is_array($found) ? $found : [], static fn ($member): bool => $member instanceof User));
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
        $after = null; // where the pass goes on from: the `created` and `_id` of the last member read (members come newest first)
        $read = 0;
        if ($pass !== null) {
            if ((int) ($pass['started'] ?? 0) > time() - self::STALE) {
                return false;
            }
            // A pass that died: of the requests that find it so, the one that removes its record takes it over, from where it stopped
            if (!isset($pass['_id']) || !$this->records->claim('entities', (string) $pass['_id'])) {
                return false;
            }
            $stopped = $pass['after'] ?? null;
            if (is_array($stopped) && is_int($stopped['created'] ?? null) && is_string($stopped['id'] ?? null) && $stopped['id'] !== '') {
                $after = ['created' => $stopped['created'], 'id' => $stopped['id']];
            }
            $read = $after === null ? 0 : max(0, (int) ($pass['offset'] ?? 0));
        }
        $record = ['entity_subtype' => TokenIndexPass::class, 'uuid' => self::PASS_UUID, 'owner' => '', 'created' => time(), 'done' => false, 'offset' => $read, 'after' => $after, 'started' => time()];
        // The uuid is kept once: if another request started a pass meanwhile, this one makes none
        $id = $this->records->save('entities', $record);
        if ($id === false) {
            return false;
        }
        $record['_id'] = $id;

        $indexed = 0;
        for (;;) {
            $members = $this->membersAfter($after);
            if ($members === []) {
                break;
            }
            foreach ($members as $member) {
                $after = ['created' => (int) $member->created, 'id' => (string) $member->getID()];
                $read++;
                if (!$member instanceof User || $member->isClosed() || $member->isBanned()) {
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
                    } else {
                        $this->logger->warning('An IndieAuth token issued before the index could not be indexed: its app has to be authorised again.');
                    }
                }
            }
            $record['offset'] = $read;
            $record['after'] = $after;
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
