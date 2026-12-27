<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Tests;

use Idno\Core\Idno;
use Idno\Core\Webservice;
use Idno\Entities\User;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;
use IdnoPlugins\IndiePub\Entities\IssuedToken;
use IdnoPlugins\IndiePub\Entities\TokenIndexPass;
use IdnoPlugins\IndiePub\Service\Grant;
use IdnoPlugins\IndiePub\Service\Tokens;

/**
 * An access token is found through an index of the tokens' hashes, and the member's own list of tokens decides: an app authorised before the index
 * existed keeps working, and a token taken out of the list (revoked, by any page, or by closing the account) stops working at once. Every check asks
 * the token endpoint over HTTP, as an app does.
 */
final class IndieAuthTokenIndexTest extends \Tests\IdnoTestCase
{
    private const CLIENT = 'https://client.example/';

    /** @var list<User> */
    private array $members = [];

    /** Deletes the members the test created. */
    protected function tearDown(): void
    {
        foreach ($this->members as $member) {
            $fresh = User::getByUUID($member->getUUID(), false);
            if ($fresh instanceof User) {
                $fresh->delete();
            }
        }
        $this->members = [];
        parent::tearDown();
    }

    /** Creates and keeps a member with a random handle built from the given name, so the test can remove it afterwards. */
    private function member(string $name): User
    {
        $member = new User();
        $member->handle = $name . substr(bin2hex(random_bytes(4)), 0, 8);
        $member->email = $member->handle . '@example.com';
        $member->setPassword(bin2hex(random_bytes(12)));
        $member->setTitle(ucfirst($name));
        $this->assertNotFalse($member->save(true));
        $this->members[] = $member;

        return $member;
    }

    /** The service that issues and looks up IndieAuth tokens. */
    private function tokens(): Tokens
    {
        return Idno::container()->get(Tokens::class);
    }

    /** The record store the site keeps its entities in. */
    private function records(): RecordStore
    {
        return Idno::container()->get(RecordStore::class);
    }

    /**
     * A token stored as versions before the index stored them: in the member's list only, and the site's pass over earlier tokens not yet made.
     */
    private function storeTheOldWay(User $member, string $token, string $scope = 'create'): void
    {
        $this->plantInTheList($member, $token, $scope);
        $this->setPass(null);
    }

    /** Stores a token in the member's own list of tokens, as earlier versions did, with no index entry. */
    private function plantInTheList(User $member, string $token, string $scope = 'create'): void
    {
        $member->indieauth_tokens = [$token => ['me' => 'https://member.example/', 'redirect_uri' => self::CLIENT . 'callback', 'scope' => $scope, 'client_id' => self::CLIENT, 'issued_at' => 1560000000]];
        $this->assertNotFalse($member->save(true));
    }

    /**
     * Sets the stored state of the pass over earlier tokens (null: never made).
     *
     * @param array<string, mixed>|null $state the pass record's fields to store; null stores no pass record
     */
    private function setPass(?array $state): void
    {
        $stored = $this->records()->findByUuid('entities', Tokens::PASS_UUID);
        if ($stored !== null) {
            $this->records()->delete('entities', (string) $stored['_id']);
        }
        if ($state !== null) {
            $this->assertNotFalse($this->records()->save('entities', $state + ['entity_subtype' => TokenIndexPass::class, 'uuid' => Tokens::PASS_UUID, 'owner' => '', 'created' => time()]));
        }
    }

    /**
     * The index records stored for a token.
     *
     * @return list<array<string, mixed>> the index's entries for a token
     */
    private function entries(string $token): array
    {
        return $this->records()->find('entities', Criteria::fromLegacyArray(['entity_subtype' => IssuedToken::class, 'key_hash' => hash('sha256', $token)]), 10, 0);
    }

    /**
     * What the token endpoint says of a token: its status and, when it knows the token, what it describes.
     *
     * @return array{0: int, 1: array<string, string>} the HTTP status of the answer, and the fields it describes the token with (empty unless the status is 200)
     */
    private function verify(string $token): array
    {
        $answer = Webservice::get(Idno::site()->config()->getURL() . 'indieauth/token', [], ['Authorization: Bearer ' . $token]);
        parse_str((string) $answer['content'], $data);

        return [(int) $answer['response'], (int) $answer['response'] === 200 ? $data : []];
    }

    /** Issues a token to the member through the token service, with the given scope; returns the token. */
    private function issue(User $member, string $scope = 'create'): string
    {
        return $this->tokens()->issue($member, new Grant($member->getID(), self::CLIENT, self::CLIENT . 'callback', $scope));
    }

    /** Catches: apps authorised before the upgrade being logged out (their tokens are in the members' lists and in no index). */
    public function testATokenIssuedBeforeTheIndexStillAuthenticates(): void
    {
        $ann = $this->member('ann');
        $ben = $this->member('ben');
        // a token of an earlier version: 32 hex characters
        $annToken = bin2hex(random_bytes(16));
        $benToken = bin2hex(random_bytes(32));
        $this->storeTheOldWay($ann, $annToken, 'create update');
        $this->storeTheOldWay($ben, $benToken);
        $this->assertSame([], $this->entries($annToken));

        [$status, $data] = $this->verify($annToken);
        $this->assertSame(200, $status);
        $this->assertSame($ann->getIndieAuthURL(), $data['me']);
        $this->assertSame('create update', $data['scope']);

        $this->assertCount(1, $this->entries($annToken), 'the token is found through the index from now on');
        $this->assertCount(1, $this->entries($benToken), 'one pass indexes every member\'s tokens');
        [$status, $data] = $this->verify($benToken);
        $this->assertSame(200, $status);
        $this->assertSame($ben->getIndieAuthURL(), $data['me']);
    }

    /** Catches: a revoked token still letting an app post, whether the token was revoked here or taken out of the list by another page. */
    public function testARevokedTokenNoLongerAuthenticates(): void
    {
        $cat = $this->member('cat');
        $revoked = $this->issue($cat);
        $kept = $this->issue($cat);
        $this->assertSame(200, $this->verify($revoked)[0]);

        $this->assertTrue($this->tokens()->revoke(User::getByUUID($cat->getUUID(), false), $revoked));

        $this->assertSame(404, $this->verify($revoked)[0]);
        $this->assertSame([], $this->entries($revoked));
        $this->assertSame(200, $this->verify($kept)[0], 'the member\'s other app is not touched');

        // taken out of the list by code that knows nothing of the index, as a page of an earlier version did
        $fresh = User::getByUUID($cat->getUUID(), false);
        $fresh->indieauth_tokens = [];
        $this->assertNotFalse($fresh->save(true));
        $this->assertCount(1, $this->entries($kept));

        $this->assertSame(404, $this->verify($kept)[0]);
        $this->assertSame([], $this->entries($kept), 'the entry the list no longer confirms is deleted');
    }

    /** Catches: an index entry outliving User::close(), so that the app of an account being deleted could still post. */
    public function testAClosedAccountsTokenNoLongerAuthenticates(): void
    {
        $dee = $this->member('dee');
        $token = $this->issue($dee);
        $this->assertSame(200, $this->verify($token)[0]);

        $this->assertTrue(User::getByUUID($dee->getUUID(), false)->close());

        $this->assertSame(404, $this->verify($token)[0]);
        $this->assertSame([], $this->entries($token));
    }

    /** Catches: an index entry that names the wrong member (written by a bug, or into the database by hand) signing an app in as that member. */
    public function testATokenOfAnotherMemberNeverAuthenticatesThisOne(): void
    {
        $eve = $this->member('eve');
        $fay = $this->member('fay');
        $faysToken = $this->issue($fay);
        $evesToken = $this->issue($eve);
        foreach ($this->entries($faysToken) as $entry) {
            $entry['user_id'] = $eve->getID();
            $entry['owner'] = $eve->getUUID();
            $this->assertNotFalse($this->records()->save('entities', $entry));
        }

        [$status, $data] = $this->verify($faysToken);
        $this->assertNotSame($eve->getIndieAuthURL(), $data['me'] ?? null);
        $this->assertSame(404, $status, 'Eve\'s list does not hold the token, so the entry is not believed');
        $this->assertSame([], $this->entries($faysToken), 'and it is deleted');

        [$status, $data] = $this->verify($evesToken);
        $this->assertSame(200, $status);
        $this->assertSame($eve->getIndieAuthURL(), $data['me'], 'Eve\'s own token is hers');
    }

    /** Catches: an index entry that names the member only by public id (`user_uuid`) signing an app in as that member: it names no one now. */
    public function testATokenIndexedOnlyByPublicIdAuthenticatesNoOne(): void
    {
        $ida = $this->member('ida');
        $token = $this->issue($ida);
        foreach ($this->entries($token) as $entry) {
            unset($entry['user_id']);
            $entry['user_uuid'] = $ida->getUUID();
            $this->assertNotFalse($this->records()->save('entities', $entry));
        }

        [$status, $data] = $this->verify($token);

        $this->assertSame(404, $status);
    }

    /** Catches: any request with an unknown token starting a scan of every member while another request is already making the pass. */
    public function testAnUnknownTokenDoesNotStartASecondPassWhileOneIsRunning(): void
    {
        $gil = $this->member('gil');
        $token = bin2hex(random_bytes(32));
        $this->plantInTheList($gil, $token);
        $this->setPass(['done' => false, 'offset' => 0, 'started' => time()]);

        $this->assertSame(404, $this->verify($token)[0], 'the token is not reached until the running pass gets to it');
        $this->assertSame([], $this->entries($token), 'and this request scanned nobody');

        // a pass whose request died (no sign of life for longer than a pass may take) is taken over, and finishes
        $this->setPass(['done' => false, 'offset' => 0, 'started' => time() - 3600]);
        $this->assertSame(200, $this->verify($token)[0]);
        $this->assertCount(1, $this->entries($token));
        $this->assertTrue((bool) ($this->records()->findByUuid('entities', Tokens::PASS_UUID)['done'] ?? false), 'the pass is recorded as made');

        // once made, an unknown token costs one lookup: a token written into a list afterwards, behind the service's back, is not found
        $late = bin2hex(random_bytes(32));
        $this->plantInTheList($gil, $late);
        $this->assertSame(404, $this->verify($late)[0]);
        $this->assertSame([], $this->entries($late));
    }

    /**
     * Catches: a member who is removed while the pass over earlier tokens is under way making the pass skip the next member, whose app then has to be
     * authorised again (the pass counted members read, so everyone after the removed one moved up a place).
     */
    public function testAMemberRemovedWhilePassIsRunningMakesItSkipNobody(): void
    {
        $this->setPass(null);
        $base = time() + 100000; // newer than every member the site has, so these are the pass's first
        $ids = [];
        $tokens = [];
        for ($i = 0; $i < 53; $i++) {
            $token = bin2hex(random_bytes(32));
            $id = $this->records()->save('entities', [
                'entity_subtype' => User::class,
                'handle' => 'passed' . $i . bin2hex(random_bytes(3)),
                'email' => 'passed' . $i . '@example.com',
                'owner' => '',
                'access' => 'PUBLIC',
                'created' => $base - $i, // $ids[0] is the newest
                'indieauth_tokens' => [$token => ['scope' => 'create', 'client_id' => self::CLIENT, 'redirect_uri' => self::CLIENT . 'callback', 'issued_at' => 1560000000]],
            ]);
            $this->assertNotFalse($id);
            $ids[] = $id;
            $tokens[] = $token;
        }
        $real = $this->records();
        $removeAfterFirstPage = $ids[10];
        $service = new Tokens(new class ($real, $removeAfterFirstPage) implements RecordStore {
            private bool $removed = false;

            /** Wraps the record store the service reads and writes through; the victim record is the member removed during the pass. */
            public function __construct(private readonly RecordStore $inner, private readonly string $victim)
            {
            }

            /** Saves through the wrapped store; when the pass saves a later page of its progress, removes the victim member first. */
            public function save(string $collection, array $record): string|false
            {
                $saved = $this->inner->save($collection, $record);
                if (!$this->removed && ($record['entity_subtype'] ?? '') === TokenIndexPass::class && empty($record['done']) && ($record['offset'] ?? 0) > 0) {
                    $this->removed = true;
                    $this->inner->delete('entities', $this->victim); // a member is deleted between two pages
                }

                return $saved;
            }

            /** Passes the call to the wrapped store. */
            public function findById(string $collection, string $id): ?array
            {
                return $this->inner->findById($collection, $id);
            }

            /** Passes the call to the wrapped store. */
            public function findByUuid(string $collection, string $uuid): ?array
            {
                return $this->inner->findByUuid($collection, $uuid);
            }

            /** Passes the call to the wrapped store. */
            public function findLatest(string $collection): ?array
            {
                return $this->inner->findLatest($collection);
            }

            /** Passes the call to the wrapped store. */
            public function find(string $collection, Criteria $criteria, int $limit, int $offset): array
            {
                return $this->inner->find($collection, $criteria, $limit, $offset);
            }

            /** Passes the call to the wrapped store. */
            public function count(string $collection, Criteria $criteria): int
            {
                return $this->inner->count($collection, $criteria);
            }

            /** Passes the call to the wrapped store. */
            public function delete(string $collection, string $id): bool
            {
                return $this->inner->delete($collection, $id);
            }

            /** Passes the call to the wrapped store. */
            public function claim(string $collection, string $id): bool
            {
                return $this->inner->claim($collection, $id);
            }

            /** Passes the call to the wrapped store. */
            public function deleteAll(string $collection): bool
            {
                return $this->inner->deleteAll($collection);
            }
        }, new \Psr\Log\NullLogger());

        try {
            $service->ownerOf(bin2hex(random_bytes(32))); // an unknown token starts the pass
            $skipped = [];
            foreach ($tokens as $i => $token) {
                if ($ids[$i] !== $removeAfterFirstPage && $this->entries($token) === []) {
                    $skipped[] = $i;
                }
            }
            $this->assertSame([], $skipped, 'every member who is still there has their token indexed');
        } finally {
            foreach ($ids as $id) {
                $real->delete('entities', $id);
            }
            foreach ($tokens as $token) {
                foreach ($this->entries($token) as $entry) {
                    $real->delete('entities', (string) $entry['_id']);
                }
            }
            $this->setPass(null);
        }
    }
}
