<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Tests;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Core\Plugins;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Main;
use IdnoPlugins\Atmosphere\Record\Tid;
use IdnoPlugins\Atmosphere\Service\BlueskyLookup;
use IdnoPlugins\Atmosphere\Service\EntitySync;
use IdnoPlugins\Atmosphere\Service\Connection;
use IdnoPlugins\Atmosphere\Service\FeedSync;
use IdnoPlugins\Atmosphere\Service\PendingAuthorisation;
use IdnoPlugins\Atmosphere\Service\PendingRemovals;
use IdnoPlugins\Atmosphere\Service\PostSource;
use IdnoPlugins\Atmosphere\Service\PostSync;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What a member's posts become on their own PDS, and when: written once, replaced under the same key when edited, deleted when the post is deleted,
 * made private, or taken down, and never written from a private site. The PDS and Bluesky's public API are stubbed at the HTTP client: every request
 * the plugin makes is recorded here, and none leaves the machine.
 */
final class EntitySyncTest extends \Tests\IdnoTestCase
{
    private const DID = 'did:plc:ewvi7nxzyoun6zhxrhs64oiz';
    private const PDS = 'https://pds.example';
    private const TOKEN = 'secret-access-token-value';

    private static LexiconValidator $validator;

    private static array $dpopKey;

    private static bool $hooked = false;

    /** @var list<array{method: string, url: string, nsid: string, json: ?array, headers: array}> every request made to the PDS */
    private array $requests = [];

    /** @var array<string, callable(array): array{0: int, 1: array}> answers of the PDS by XRPC method; the default is a PDS where all is well */
    private array $answers = [];

    /** @var list<Entity> */
    private array $toDelete = [];

    private array $settings = [];

    private mixed $session = null;

    /** @var array<string, callable> run once, as the PDS receives its next request of that XRPC method: what happens on the site while a sync is waiting for the PDS */
    private array $meanwhile = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$validator = new LexiconValidator([__DIR__ . '/fixtures/lexicons', dirname(__DIR__) . '/lexicons']);
        self::$dpopKey = ATProtoClient::generateDPoPKeyPair();
    }

    protected function setUp(): void
    {
        $this->requests = [];
        $this->answers = [];
        $this->meanwhile = [];
        $user = $this->user();
        $this->swapUser($user);
        $this->session = $user->standardsitesync_session;
        $this->settings = [
            'atmosphere_enabled' => Idno::site()->config()->atmosphere_enabled,
            'walled_garden'      => Idno::site()->config()->walled_garden ?? null,
        ];
        Idno::site()->config()->walled_garden = false;
        // Off, so that the plugin's hooks (once a test has registered them) do nothing unless a test turns them on
        Idno::site()->config()->atmosphere_enabled = false;

        ATProtoClient::useClient(new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $this->pds($method, $url, $options)));
    }

    protected function tearDown(): void
    {
        ATProtoClient::useClient(null);
        foreach ($this->settings as $name => $value) {
            Idno::site()->config()->$name = $value;
        }
        $user = $this->user();
        $user->standardsitesync_session = $this->session;
        foreach (['uri', 'cid', 'hash'] as $field) {
            $user->{'standardsitesync_series_' . $field} = null;
        }
        $user->standardsitesync_bluesky = null;
        $user->standardsitesync_failure = null;
        $user->standardsitesync_pending_removals = null;
        $user->save(true);
        foreach ($this->toDelete as $entity) {
            $entity->delete();
        }
        $this->toDelete = [];
    }

    private function pds(string $method, string $url, array $options): MockResponse
    {
        $body = $options['body'] ?? null;
        $request = [
            'method'  => $method,
            'url'     => $url,
            'nsid'    => basename((string) parse_url($url, PHP_URL_PATH)),
            'json'    => is_string($body) ? json_decode($body, true) : null,
            'headers' => $options['normalized_headers'] ?? [],
        ];
        $this->requests[] = $request;
        if (isset($this->meanwhile[$request['nsid']])) {
            $happens = $this->meanwhile[$request['nsid']];
            unset($this->meanwhile[$request['nsid']]);
            $happens();
        }
        [$status, $answer] = isset($this->answers[$request['nsid']]) ? ($this->answers[$request['nsid']])($request) : $this->defaultAnswer($request);

        return new MockResponse(json_encode($answer), ['http_code' => $status]);
    }

    private function defaultAnswer(array $request): array
    {
        if ($request['nsid'] === 'putRecord' || $request['nsid'] === 'com.atproto.repo.putRecord') {
            $json = $request['json'];

            return [200, ['uri' => 'at://' . $json['repo'] . '/' . $json['collection'] . '/' . $json['rkey'], 'cid' => $this->cidOf($json['record'])]];
        }

        return [200, []];
    }

    private function cidOf(mixed $value): string
    {
        return 'bafyrei' . substr(strtr(hash('sha256', (string) json_encode($value)), '0189', 'abcd'), 0, 52);
    }

    /** Change a post as stored, as somebody else on the site would while a sync waits for the PDS. The plugin's hooks see nothing: the sync under test is the only one. */
    private function change(string $id, callable $change): void
    {
        $enabled = Idno::site()->config()->atmosphere_enabled;
        Idno::site()->config()->atmosphere_enabled = false;
        $before = Idno::site()->db()->setIgnoreAccess(true);
        try {
            $entity = Entity::getByID($id);
            $change($entity);
            $entity->save(true);
        } finally {
            Idno::site()->db()->setIgnoreAccess($before);
            Idno::site()->config()->atmosphere_enabled = $enabled;
        }
    }

    private function storedPost(string $id): Entity
    {
        $before = Idno::site()->db()->setIgnoreAccess(true);
        try {
            return Entity::getByID($id);
        } finally {
            Idno::site()->db()->setIgnoreAccess($before);
        }
    }

    /** The member connects an account, and the administrator turns syncing on. */
    private function connect(bool $bluesky = false): void
    {
        $user = $this->user();
        $user->standardsitesync_session = [
            'did'          => self::DID,
            'pds'          => self::PDS,
            'access_token' => self::TOKEN,
            'expires_at'   => time() + 3600,
            'dpop_key'     => self::$dpopKey,
        ];
        $user->standardsitesync_bluesky = $bluesky;
        $user->save(true);
        Idno::site()->config()->atmosphere_enabled = true;
    }

    private function sync(): EntitySync
    {
        return Idno::container()->get(EntitySync::class);
    }

    /** @return list<array> the bodies of the requests to one XRPC method */
    private function sent(string $method): array
    {
        return array_values(array_map(
            static fn (array $request): array => $request['json'],
            array_filter($this->requests, static fn (array $request): bool => $request['nsid'] === $method)
        ));
    }

    private function status(string $body, array $more = []): \IdnoPlugins\Status\Status
    {
        $status = new \IdnoPlugins\Status\Status();
        $status->body = $body;
        foreach ($more as $name => $value) {
            $status->$name = $value;
        }
        $status->setAccess('PUBLIC');
        $status->setPublishStatus('published');
        $this->store($status);

        return $status;
    }

    /** Save a post as a member would, with the plugin's hooks (once a test has registered them) seeing nothing: a test follows them on purpose, not by chance. */
    private function store(Entity $entity): void
    {
        $enabled = Idno::site()->config()->atmosphere_enabled;
        Idno::site()->config()->atmosphere_enabled = false;
        try {
            $this->assertNotFalse($entity->save());
        } finally {
            Idno::site()->config()->atmosphere_enabled = $enabled;
        }
        $this->toDelete[] = $entity;
    }

    /** A status update is written to the PDS as a record in Idno's own lexicon, once; nothing goes to Bluesky unless the member asked. */
    public function testAStatusUpdateIsWrittenOnceInIdnosOwnLexiconAndNotToBluesky(): void
    {
        $this->connect();
        $status = $this->status('Hello from the newsroom #first');

        $this->assertTrue($this->sync()->sync($status));

        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertCount(1, $puts);
        $this->assertSame([], self::$validator->validateInput('com.atproto.repo.putRecord', $puts[0]));
        $this->assertSame([], self::$validator->validateRecord($puts[0]['record']));
        $this->assertSame('co.idno.feed.status', $puts[0]['collection']);
        $this->assertSame(self::DID, $puts[0]['repo']);
        $this->assertTrue(Tid::isValid($puts[0]['rkey']));
        $this->assertArrayNotHasKey('swapRecord', $puts[0]);
        $this->assertSame('Hello from the newsroom #first', $puts[0]['record']['text']);
        $this->assertSame($status->getURL(), $puts[0]['record']['url']);
        $this->assertSame('at://' . self::DID . '/co.idno.feed.status/' . $puts[0]['rkey'], $status->standardsitesync_record_uri);
        $this->assertFalse(PostSync::hasRecord($status));

        // Written again with nothing changed: nothing is sent
        $this->assertFalse($this->sync()->sync($status));
        $this->assertCount(1, $this->sent('com.atproto.repo.putRecord'));
    }

    /** A member who asked for Bluesky posts gets one, and the record of their own lexicon names it. */
    public function testAMemberWhoAsksGetsABlueskyPostAndTheRecordNamesIt(): void
    {
        $this->connect(true);
        $status = $this->status('Both places');

        $this->sync()->sync($status);

        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame(['app.bsky.feed.post', 'co.idno.feed.status'], array_column($puts, 'collection'));
        $this->assertSame([], self::$validator->validateRecord($puts[0]['record']));
        $this->assertSame([], self::$validator->validateRecord($puts[1]['record']));
        $this->assertSame($status->standardsitesync_post_uri, $puts[1]['record']['bskyPostRef']['uri']);
        $this->assertSame('https://bsky.app/profile/' . self::DID . '/post/' . $puts[0]['rkey'], $status->getPosseLinks()['bluesky'][0]['url']);
    }

    /** An edit replaces the record under the same key, written against the version this site wrote last. */
    public function testAnEditReplacesTheRecordUnderTheSameKeyAgainstTheVersionWritten(): void
    {
        $this->connect();
        $status = $this->status('First version');
        $this->sync()->sync($status);
        $first = $this->sent('com.atproto.repo.putRecord')[0];
        $cid = $status->standardsitesync_record_cid;

        $status->body = 'Second version';
        $this->assertTrue($this->sync()->sync($status));

        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertCount(2, $puts);
        $this->assertSame($first['rkey'], $puts[1]['rkey']);
        $this->assertSame($cid, $puts[1]['swapRecord']);
        $this->assertSame('Second version', $puts[1]['record']['text']);
    }

    /** A record the member changed on their PDS is replaced by this site's version; one they deleted there is not put back. */
    public function testARecordChangedOnThePdsIsReplacedAndOneDeletedThereIsNotPutBack(): void
    {
        $this->connect();
        $status = $this->status('Original');
        $this->sync()->sync($status);

        // Changed elsewhere: the swap is refused, the record is still there, so this site's version is written without the swap
        $this->answers['com.atproto.repo.putRecord'] = function (array $request): array {
            return isset($request['json']['swapRecord']) ? [400, ['error' => 'InvalidSwap', 'message' => 'Record was at someothercid']] : $this->defaultAnswer($request);
        };
        $this->answers['com.atproto.repo.getRecord'] = fn (): array => [200, ['uri' => 'x', 'cid' => 'y', 'value' => []]];
        $status->body = 'Edited here';
        $this->sync()->sync($status);
        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertCount(3, $puts);
        $this->assertArrayNotHasKey('swapRecord', $puts[2]);
        $this->assertSame('Edited here', $puts[2]['record']['text']);

        // Deleted elsewhere: nothing is written, and the post remembers it so it is not tried again
        $this->answers['com.atproto.repo.getRecord'] = fn (): array => [400, ['error' => 'RecordNotFound']];
        $status->body = 'Edited again';
        $this->sync()->sync($status);
        $this->assertCount(4, $this->sent('com.atproto.repo.putRecord'), 'Only the refused swap was sent');
        $this->assertTrue($status->standardsitesync_record_gone);
        $this->assertNull($status->standardsitesync_record_uri);
        $status->body = 'Edited a third time';
        $this->sync()->sync($status);
        $this->assertCount(4, $this->sent('com.atproto.repo.putRecord'));
    }

    /** Nothing is written from a private site, whoever asks, and nothing is put forward for it. */
    public function testNothingIsWrittenFromAPrivateSite(): void
    {
        $this->connect();
        $status = $this->status('A private site speaks to nobody');
        Idno::site()->config()->walled_garden = true;

        $this->assertFalse($this->sync()->sync($status));
        $this->assertNull($this->sync()->actionFor($status));
        $this->assertSame([], $this->requests);
    }

    /** Only a public, published post is written: a draft and a post for members only are not. */
    public function testOnlyPublicPublishedPostsAreWritten(): void
    {
        $this->connect();
        $members = $this->status('Members only');
        $members->setAccess('SITE');
        $draft = new \IdnoPlugins\Status\Status();
        $draft->body = 'Not ready';
        $draft->setAccess('PUBLIC');
        $draft->setPublishStatus('draft');

        $this->assertNull($this->sync()->actionFor($members));
        $this->assertFalse($this->sync()->shouldSync($draft));
        $this->assertSame([], $this->requests);
    }

    /** Saving, editing, making private, publishing again, taking down and deleting a post, through the plugin's hooks. */
    public function testSavingEditingHidingTakingDownAndDeletingAPostThroughTheHooks(): void
    {
        if (!self::$hooked && !Idno::site()->plugins()->get('Atmosphere')) {
            // The plugin is not among the ones this process loaded: made here once, which registers its hooks
            new Main();
        }
        self::$hooked = true;
        if (Idno::site()->queue()->isAsynchronous()) {
            $this->markTestSkipped('The hooks are followed through a queue that runs events at once.');
        }
        $this->connect();

        // Saved: written
        $status = new \IdnoPlugins\Status\Status();
        $status->body = 'Through the hooks';
        $status->setAccess('PUBLIC');
        $this->assertNotFalse($status->save());
        $this->toDelete[] = $status;
        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertCount(1, $puts);
        $rkey = $puts[0]['rkey'];
        $this->assertNotNull(Entity::getByID($status->getID())->standardsitesync_record_uri);
        $this->assertSame($status->standardsitesync_record_uri, Entity::getByID($status->getID())->standardsitesync_record_uri, 'The copy that was saved knows its record');
        $this->assertCount(1, $this->requests, 'Remembering the record on the post is not a change to write');

        // Saved again without a change: nothing
        $status->save();
        $this->assertCount(1, $this->requests);

        // Edited: replaced under the same key
        $status->body = 'Through the hooks, edited';
        $status->save();
        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertCount(2, $puts);
        $this->assertSame($rkey, $puts[1]['rkey']);
        $this->assertSame([], $this->sent('com.atproto.repo.deleteRecord'));

        // Made private: deleted, and the post no longer claims a record
        $status->setAccess('SITE');
        $status->save();
        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertCount(1, $deletes);
        $this->assertSame($rkey, $deletes[0]['rkey']);
        $this->assertFalse($this->sync()->hasRemoteRecord(Entity::getByID($status->getID())));

        // Public again: written under the key it had
        $status->setAccess('PUBLIC');
        $status->save();
        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertCount(3, $puts);
        $this->assertSame($rkey, $puts[2]['rkey']);

        // Taken down by the moderators: the copy on the member's PDS is deleted too; put back, it is written again
        $stored = Entity::getByID($status->getID());
        $stored->moderate(Entity::MODERATION_REMOVED);
        $stored->save(true);
        $this->assertCount(2, $this->sent('com.atproto.repo.deleteRecord'));
        $stored->unmoderate();
        $stored->save(true);
        $this->assertCount(4, $this->sent('com.atproto.repo.putRecord'));

        // Deleted: deleted
        array_shift($this->toDelete);
        Entity::getByID($status->getID())->delete();
        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertCount(3, $deletes);
        $this->assertSame($rkey, $deletes[2]['rkey']);
    }

    /** A refusal by the PDS is noted for the member without what the server said, and the post is saved all the same. */
    public function testARefusalIsNotedForTheMemberWithoutTheServersWordsAndDoesNotStopTheSave(): void
    {
        $this->connect();
        $this->answers['com.atproto.repo.putRecord'] = fn (): array => [500, ['error' => 'InternalServerError', 'message' => 'secret-access-token-value leaked']];
        $status = $this->status('Will be refused');

        $this->assertFalse($this->sync()->sync($status));

        $failure = Main::getSyncFailure(\Idno\Entities\User::getByID($this->user()->getID()));
        $this->assertSame('failed', $failure['kind']);
        $this->assertSame('500 InternalServerError', $failure['detail']);
        $this->assertStringNotContainsString('leaked', (string) json_encode($failure));
        $this->assertNotEmpty($status->getID());
    }

    /** A reply to a Bluesky post names its parent and the root of its thread; a reply to anything else is not written as a Bluesky post. */
    public function testAReplyToABlueskyPostNamesItsParentAndRoot(): void
    {
        $this->connect(true);
        $parent = 'at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.feed.post/3kkrxs4nxvk2a';
        $root = ['uri' => 'at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.feed.post/3kkrxs4nxvk25', 'cid' => 'bafyreig2fjxi3rptqdgylg7e5hmjl6mcke7rn2b6cugzlqq3i4zu6rq52q'];
        $lookup = new BlueskyLookup(new MockHttpClient(function (string $method, string $url) use ($parent, $root): MockResponse {
            $this->assertStringStartsWith(BlueskyLookup::API . 'app.bsky.feed.getPosts?uris=', $url);

            return new MockResponse((string) json_encode(['posts' => [[
                'uri'    => $parent,
                'cid'    => 'bafyreidfayvfuwqa7qlnopdjiqrxzs6blmoeu4rujcjtnci5beludirz2a',
                'record' => ['reply' => ['root' => $root, 'parent' => $root]],
            ]]]));
        }));
        $posts = new PostSync($lookup, new PostSource(Idno::site()->config(), Idno::site()->language(), Idno::site()->plugins()));
        $client = new ATProtoClient(Main::getATProtoSessionForUser($this->user()));

        $reply = $this->status('Agreed', ['inreplyto' => ['https://bsky.app/profile/did:plc:z72i7hdynmk6r22z27h6tvur/post/3kkrxs4nxvk2a']]);
        $posts->sync($client, $reply);
        $elsewhere = $this->status('Agreed with somebody else', ['inreplyto' => ['https://elsewhere.example/post/1']]);

        $record = $this->sent('com.atproto.repo.putRecord')[0]['record'];
        $this->assertSame([], self::$validator->validateRecord($record));
        $this->assertSame($parent, $record['reply']['parent']['uri']);
        $this->assertSame($root, $record['reply']['root']);
        $this->assertSame(PostSync::SKIPPED, $posts->sync($client, $elsewhere));
        $this->assertCount(1, $this->sent('com.atproto.repo.putRecord'));
    }

    /** A video post is written as a record only while the Video plugin is enabled, and as one that names the Bluesky post it came from. */
    public function testAVideoIsWrittenOnlyWhileTheVideoPluginIsOn(): void
    {
        $this->connect();
        $video = new \IdnoPlugins\Video\Video();
        foreach ([
            'video_source'   => 'link',
            'title'          => 'Watch this',
            'body'           => '<p>From <a href="https://city.example/">the city</a>.</p>',
            'video_url'      => 'https://bsky.app/profile/bsky.app/post/3n2opitysuc2j',
            'video_provider' => 'bluesky',
            'video_id'       => '3n2opitysuc2j',
            'video_did'      => 'did:plc:z72i7hdynmk6r22z27h6tvur',
            'video_cid'      => 'bafkreiapzmyzxc72yow7zhko4fgykat7ppbcvnz4wv7okwcwnesbasy5um',
            'video_ratio'    => 1.5,
        ] as $name => $value) {
            $video->$name = $value;
        }
        $video->setAccess('PUBLIC');
        $video->setPublishStatus('published');
        $this->store($video);

        $plugins = new class extends Plugins {
            public bool $videoOn = false;

            public function __construct()
            {
            }

            public function get($plugin)
            {
                return $plugin === 'Video' && $this->videoOn;
            }
        };
        $source = new PostSource(Idno::site()->config(), Idno::site()->language(), $plugins);
        $feed = new FeedSync($source);
        $client = new ATProtoClient(Main::getATProtoSessionForUser($this->user()));

        $this->assertNull($source->kind($video));
        $this->assertSame(PostSync::SKIPPED, $feed->sync($client, $video));
        $this->assertSame([], $this->requests, 'Nothing is written for a video while the plugin is off');

        $plugins->videoOn = true;
        $this->assertSame('video', $source->kind($video));
        $this->assertSame(PostSync::CREATED, $feed->sync($client, $video));

        $record = $this->sent('com.atproto.repo.putRecord')[0]['record'];
        $this->assertSame('co.idno.feed.video', $record['$type']);
        $this->assertSame([], self::$validator->validateRecord($record));
        $this->assertSame('at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.feed.post/3n2opitysuc2j', $record['videoRecord']);
    }

    /** A member who disconnects while a sync is waiting for the PDS stays disconnected: the sync does not write their old session back, and writes nothing more. */
    public function testAMemberWhoDisconnectsDuringASyncStaysDisconnected(): void
    {
        $this->connect(true);
        $status = $this->status('Written while the member disconnects');
        $this->meanwhile['com.atproto.repo.putRecord'] = function (): void {
            $member = \Idno\Entities\User::getByID($this->user()->getID());
            $member->standardsitesync_session = [];
            $member->save(true);
        };

        $this->sync()->sync($status);

        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertFalse(Main::isUserConnected($member));
        $this->assertEmpty($member->standardsitesync_session);
        $this->assertCount(1, $this->sent('com.atproto.repo.putRecord'), 'Nothing is written after the member disconnected');
    }

    /** A post made private while its Bluesky post was being written ends with no record left, stays private, and nothing more is written for it. */
    public function testAPostMadePrivateDuringASyncEndsWithNoRecordAndStaysPrivate(): void
    {
        $this->connect(true);
        $status = $this->status('Made private in the middle');
        $this->meanwhile['com.atproto.repo.putRecord'] = function () use ($status): void {
            $this->change($status->getID(), fn (Entity $entity) => $entity->setAccess($this->user()->getID()));
        };

        $this->sync()->sync($status);

        $this->assertCount(1, $this->sent('com.atproto.repo.putRecord'), 'The Bluesky post was written; the record of the post itself was not');
        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertCount(1, $deletes);
        $this->assertSame('app.bsky.feed.post', $deletes[0]['collection']);
        $stored = $this->storedPost($status->getID());
        $this->assertFalse($stored->isPublic(), 'The post is still private');
        $this->assertFalse($this->sync()->hasRemoteRecord($stored));
        $this->assertEmpty($stored->getPosseLinks()['bluesky'] ?? []);
    }

    /** A takedown made while a sync is running is not undone by it: the post stays taken down and its record is removed. */
    public function testATakedownDuringASyncIsNotUndone(): void
    {
        $this->connect();
        $status = $this->status('Taken down in the middle');
        $this->meanwhile['com.atproto.repo.putRecord'] = function () use ($status): void {
            $this->change($status->getID(), fn (Entity $entity) => $entity->moderate(Entity::MODERATION_REMOVED));
        };

        $this->sync()->sync($status);

        $stored = $this->storedPost($status->getID());
        $this->assertNotSame('published', $stored->getPublishStatus(), 'The post stays taken down');
        $this->assertFalse($this->sync()->hasRemoteRecord($stored));
        $this->assertCount(1, $this->sent('com.atproto.repo.deleteRecord'));
    }

    /** A ban made while a sync is running is not overwritten by the member's copy that the sync read first. */
    public function testABanDuringASyncIsNotUndone(): void
    {
        $this->connect();
        $status = $this->status('Member banned in the middle');
        $this->meanwhile['com.atproto.repo.putRecord'] = function (): void {
            $member = \Idno\Entities\User::getByID($this->user()->getID());
            $member->banned = 1234567890;
            $member->ban_reason = 'test';
            $member->save(true);
        };

        $this->sync()->sync($status);

        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertSame(1234567890, (int) $member->banned);
        // And what the sync learned is kept: it did succeed
        $this->assertNull($member->standardsitesync_failure);

        $member->unban();
        $member->save(true);
    }

    /** A removal the PDS would not take is kept on the member and done at their next write; once it is, nothing is left waiting. */
    public function testARemovalThatFailedIsDoneAtTheNextWrite(): void
    {
        $this->connect();
        $status = $this->status('To be taken away while the PDS is down');
        $this->sync()->sync($status);
        $rkey = $this->sent('com.atproto.repo.putRecord')[0]['rkey'];

        $this->answers['com.atproto.repo.deleteRecord'] = fn (): array => [500, ['error' => 'InternalServerError']];
        $this->change($status->getID(), fn (Entity $entity) => $entity->setAccess($this->user()->getID()));
        $this->sync()->handleQueued($status);

        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertSame(1, PendingRemovals::count($member), 'the removal is kept');
        $this->assertSame('failed', Main::getSyncFailure($member)['kind']);
        $this->assertFalse($this->sync()->hasRemoteRecord($this->storedPost($status->getID())), 'the post no longer claims the record');
        $waiting = $member->standardsitesync_pending_removals[0];
        $this->assertSame(['collection', 'did', 'rkey', 'entity', 'tries', 'at', 'after'], array_keys(array_merge(array_flip(['collection', 'did', 'rkey', 'entity', 'tries', 'at', 'after']), $waiting)), 'only the key of the record and the id of its post are kept, nothing of its content');
        $this->assertSame($rkey, $waiting['rkey']);

        // The PDS is back; the member writes something else, and the waiting removal is done first (its pause is over)
        $this->answers = [];
        $member->standardsitesync_pending_removals = [array_merge($waiting, ['after' => time() - 1])];
        $member->save(true);
        $other = $this->status('Another post');
        $this->sync()->sync($other);

        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertSame($rkey, $deletes[count($deletes) - 1]['rkey']);
        $this->assertSame(0, PendingRemovals::count(\Idno\Entities\User::getByID($this->user()->getID())), 'nothing is left waiting');
    }

    /** A post hidden by a ban whose removal failed is taken off the account by the queued retry alone: a banned member writes nothing that would try it. */
    public function testARemovalThatFailedDuringABanIsDoneByTheQueuedRetry(): void
    {
        $this->connect();
        $status = $this->status('Hidden by a ban while the PDS is down');
        $this->sync()->sync($status);
        $rkey = $this->sent('com.atproto.repo.putRecord')[0]['rkey'];
        $this->answers['com.atproto.repo.deleteRecord'] = fn (): array => [500, ['error' => 'InternalServerError']];
        $this->change($status->getID(), fn (Entity $entity) => $entity->setAccess($this->user()->getID()));
        $this->sync()->handleQueued($status);

        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertSame(1, PendingRemovals::count($member));
        $waiting = $member->standardsitesync_pending_removals;
        $waiting[0]['after'] = time() - 1;
        $member->standardsitesync_pending_removals = $waiting;
        $member->banned = 1234567890;
        $member->save(true);
        try {
            $this->answers = [];
            Idno::container()->get(PendingRemovals::class)->retryFor((string) $member->getID(), $this->sync()->liveCheck());

            $deletes = $this->sent('com.atproto.repo.deleteRecord');
            $this->assertSame($rkey, $deletes[count($deletes) - 1]['rkey']);
            $this->assertSame(0, PendingRemovals::count(\Idno\Entities\User::getByID($this->user()->getID())), 'nothing is left waiting');
        } finally {
            $banned = \Idno\Entities\User::getByID($this->user()->getID());
            $banned->unban();
            $banned->save(true);
        }
    }

    /** A post that went private (its removal failed) and is public again is not taken off the account by the retry that was waiting. */
    public function testAWaitingRemovalOfAPostThatIsPublicAgainDeletesNothing(): void
    {
        $this->connect();
        $status = $this->status('Private for a moment');
        $this->sync()->sync($status);
        $this->answers['com.atproto.repo.deleteRecord'] = fn (): array => [500, ['error' => 'InternalServerError']];
        $this->change($status->getID(), fn (Entity $entity) => $entity->setAccess($this->user()->getID()));
        $this->sync()->handleQueued($status);
        $entry = \Idno\Entities\User::getByID($this->user()->getID())->standardsitesync_pending_removals;
        $this->assertCount(1, $entry);
        $before = count($this->sent('com.atproto.repo.deleteRecord'));

        // Public again, and written: the entry for its record goes
        $this->answers = [];
        $this->change($status->getID(), fn (Entity $entity) => $entity->setAccess('PUBLIC'));
        $this->sync()->sync($this->storedPost($status->getID()));
        $this->assertSame(0, PendingRemovals::count(\Idno\Entities\User::getByID($this->user()->getID())));

        // And an entry that is still there when the retry runs is dropped, not carried out, while the post is public and published
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $entry[0]['after'] = time() - 1;
        $member->standardsitesync_pending_removals = $entry;
        $member->save(true);
        Idno::container()->get(PendingRemovals::class)->retryFor((string) $member->getID(), $this->sync()->liveCheck());

        $this->assertSame($before, count($this->sent('com.atproto.repo.deleteRecord')), 'no record of the public post was deleted');
        $this->assertSame(0, PendingRemovals::count(\Idno\Entities\User::getByID($this->user()->getID())));
    }

    /** A PDS that says the record is not there has nothing to remove: the waiting removal ends. */
    public function testAWaitingRemovalEndsWhenThePdsSaysTheRecordIsGone(): void
    {
        $this->connect();
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $member->standardsitesync_pending_removals = [['did' => self::DID, 'collection' => 'co.idno.feed.status', 'rkey' => Tid::forEntity(1700000000, 'abc'), 'tries' => 1, 'at' => time() - 60, 'after' => time() - 1]];
        $member->save(true);
        $this->answers['com.atproto.repo.deleteRecord'] = fn (): array => [404, ['error' => 'RecordNotFound']];

        $left = Idno::container()->get(PendingRemovals::class)->drain($member, new ATProtoClient(Main::getATProtoSessionForUser($member)));

        $this->assertSame(0, $left);
        $this->assertSame(0, PendingRemovals::count(\Idno\Entities\User::getByID($this->user()->getID())));
    }

    /** A removal that keeps failing is tried again later and later, and given up after six tries, with the failure noted for the member. */
    public function testARemovalThatKeepsFailingIsGivenUp(): void
    {
        $this->connect();
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $member->standardsitesync_pending_removals = [['did' => self::DID, 'collection' => 'co.idno.feed.status', 'rkey' => Tid::forEntity(1700000000, 'abc'), 'tries' => 0, 'at' => time() - 60, 'after' => time() - 1]];
        $member->save(true);
        $this->answers['com.atproto.repo.deleteRecord'] = fn (): array => [500, ['error' => 'InternalServerError']];
        $removals = Idno::container()->get(PendingRemovals::class);

        $pauses = [];
        for ($try = 1; $try < PendingRemovals::MAX_RETRIES; $try++) {
            $member = \Idno\Entities\User::getByID($this->user()->getID());
            $this->assertSame(1, $removals->drain($member, new ATProtoClient(Main::getATProtoSessionForUser($member)), true));
            $pauses[] = \Idno\Entities\User::getByID($this->user()->getID())->standardsitesync_pending_removals[0]['after'] - time();
        }
        $this->assertSame($pauses, array_values(array_unique($pauses)), 'each pause is longer than the one before');
        $this->assertSame($pauses, [1200, 4800, 19200, 76800, 307200], 'twenty minutes after the first failed try, then four times as long each time');

        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertSame(0, $removals->drain($member, new ATProtoClient(Main::getATProtoSessionForUser($member)), true));
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertSame(0, PendingRemovals::count($member), 'given up');
        $this->assertSame('failed', Main::getSyncFailure($member)['kind'], 'the member is told');
    }

    /** Disconnecting tries the waiting removals first, and says how many could not be removed. */
    public function testDisconnectingTriesTheWaitingRemovalsFirst(): void
    {
        $this->connect();
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $member->standardsitesync_pending_removals = [
            ['did' => self::DID, 'collection' => 'co.idno.feed.status', 'rkey' => Tid::forEntity(1700000000, 'abc'), 'tries' => 0, 'at' => time(), 'after' => time() + 3600],
            ['did' => self::DID, 'collection' => 'co.idno.feed.status', 'rkey' => Tid::forEntity(1700000001, 'abd'), 'tries' => 0, 'at' => time(), 'after' => time() + 3600],
        ];
        $member->save(true);
        $first = true;
        $this->answers['com.atproto.repo.deleteRecord'] = function () use (&$first): array {
            $answer = $first ? [200, []] : [500, ['error' => 'InternalServerError']];
            $first = false;

            return $answer;
        };

        $left = (new Connection(new PendingAuthorisation(Idno::site()->session()), Idno::container()->get(PendingRemovals::class)))->disconnect($member);

        $this->assertSame(1, $left);
        $this->assertCount(2, $this->sent('com.atproto.repo.deleteRecord'), 'both were tried although their pause was not over');
        $this->assertFalse(Main::isUserConnected(\Idno\Entities\User::getByID($this->user()->getID())));
    }

    /** A job that started with older tokens and never refreshed them does not put them back over the ones another job stored since. */
    public function testASyncDoesNotWriteOlderTokensBackOverNewerOnes(): void
    {
        $this->connect();
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $client = new ATProtoClient(Main::getATProtoSessionForUser($member));

        $other = \Idno\Entities\User::getByID($this->user()->getID());
        $session = Main::getATProtoSessionForUser($other);
        $session['access_token'] = 'newer-access-token';
        $session['refresh_token'] = 'newer-refresh-token';
        $other->standardsitesync_session = $session;
        $other->save(true);

        Main::keepSession($member, $client, ['kind' => 'failed', 'detail' => '', 'at' => time()]);

        $stored = Main::getATProtoSessionForUser(\Idno\Entities\User::getByID($this->user()->getID()));
        $this->assertSame('newer-refresh-token', $stored['refresh_token']);
        $this->assertSame('failed', Main::getSyncFailure(\Idno\Entities\User::getByID($this->user()->getID()))['kind'], 'the failure is still noted');
    }

    /** A connection that finishes after the member was banned does not connect them or lift the ban. */
    public function testAConnectionFinishedAfterABanIsNotStored(): void
    {
        $stale = \Idno\Entities\User::getByID($this->user()->getID());
        $admin = $this->admin();
        $banned = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertTrue($banned->ban('test', (string) $admin->getID()));
        $banned->save(true);

        try {
            $this->assertFalse(Main::storeConnection($stale, ['did' => self::DID, 'access_token' => 't']));
            $member = \Idno\Entities\User::getByID($this->user()->getID());
            $this->assertTrue($member->isBanned());
            $this->assertFalse(Main::isUserConnected($member));
        } finally {
            $member = \Idno\Entities\User::getByID($this->user()->getID());
            $member->unban();
            $member->save(true);
        }
    }

    /** With the Video plugin off, a video writes nothing new (not a record, not a document), and what was written while it was on is still taken away when the video goes private. */
    public function testAVideoWithThePluginOffWritesNothingNewButItsRecordsAreStillRemoved(): void
    {
        if (Idno::site()->plugins()->get('Video')) {
            $this->markTestSkipped('The rig has the Video plugin on');
        }
        $this->connect(true);
        $video = new \IdnoPlugins\Video\Video();
        $video->title = 'Was posted while the plugin was on';
        $video->setAccess('PUBLIC');
        $video->setPublishStatus('published');
        $this->store($video);
        $tid = Tid::forEntity((int) $video->created, (string) $video->getID());
        $video->standardsitesync_post_uri = 'at://' . self::DID . '/app.bsky.feed.post/' . $tid;
        $video->standardsitesync_post_cid = 'bafyreig2fjxi3rptqdgylg7e5hmjl6mcke7rn2b6cugzlqq3i4zu6rq52q';
        $video->standardsitesync_record_uri = 'at://' . self::DID . '/co.idno.feed.video/' . $tid;
        $video->standardsitesync_record_cid = 'bafyreig2fjxi3rptqdgylg7e5hmjl6mcke7rn2b6cugzlqq3i4zu6rq52q';
        $this->store($video);

        $this->assertFalse($this->sync()->sync($video));
        $this->assertSame([], $this->requests, 'Nothing is written for a video while the plugin is off');

        $this->change($video->getID(), fn (Entity $entity) => $entity->setAccess($this->user()->getID()));
        Idno::site()->config()->atmosphere_enabled = true;
        $this->sync()->handleQueued($video);

        $deleted = array_column($this->sent('com.atproto.repo.deleteRecord'), 'collection');
        sort($deleted);
        $this->assertSame(['app.bsky.feed.post', 'co.idno.feed.video'], $deleted);
        $this->assertSame([], $this->sent('com.atproto.repo.putRecord'));
        $this->assertFalse($this->sync()->hasRemoteRecord($this->storedPost($video->getID())));
    }
}
