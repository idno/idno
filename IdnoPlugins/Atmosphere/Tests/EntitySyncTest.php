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
use Psr\Log\NullLogger;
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

    /** @var list<array{method: string, url: string, nsid: string, json: ?array, body: string, headers: array}> every request made to the PDS */
    private array $requests = [];

    /** @var array<string, callable(array): array{0: int, 1: array}> answers of the PDS by XRPC method; the default is a PDS where all is well */
    private array $answers = [];

    /** @var list<Entity> */
    private array $toDelete = [];

    private array $settings = [];

    private mixed $session = null;

    /** @var array<string, callable> run once, as the PDS receives its next request of that XRPC method: what happens on the site while a sync is waiting for the PDS */
    private array $meanwhile = [];

    /** Loads the lexicon validator and makes one DPoP key pair for all the tests. */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$validator = new LexiconValidator([__DIR__ . '/fixtures/lexicons', dirname(__DIR__) . '/lexicons']);
        self::$dpopKey = ATProtoClient::generateDPoPKeyPair();
    }

    /**
     * Clears what the fake PDS recorded, logs in the test member, keeps the settings the test will change, and routes the AT Protocol client
     * to the fake PDS.
     */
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

    /** Puts the client, the member's session and Bluesky data and the settings back, and deletes the entities the test made. */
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

    /**
     * Stands in for the member's PDS: records the request, runs what a test wanted to happen on the site meanwhile, and answers as the test
     * set up or by default.
     */
    private function pds(string $method, string $url, array $options): MockResponse
    {
        $body = $options['body'] ?? null;
        $request = [
            'method'  => $method,
            'url'     => $url,
            'nsid'    => basename((string) parse_url($url, PHP_URL_PATH)),
            'json'    => is_string($body) ? json_decode($body, true) : null,
            'body'    => is_string($body) ? $body : '',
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

    /**
     * The PDS's answer when a test set none: a stored record for putRecord, a blob reference for uploadBlob, and an empty answer for anything else.
     *
     * @param array $request the request as recorded by `pds()`: method, url, nsid, decoded json, raw body and headers
     * @return array the status code and the answer body
     */
    private function defaultAnswer(array $request): array
    {
        if ($request['nsid'] === 'putRecord' || $request['nsid'] === 'com.atproto.repo.putRecord') {
            $json = $request['json'];

            return [200, ['uri' => 'at://' . $json['repo'] . '/' . $json['collection'] . '/' . $json['rkey'], 'cid' => $this->cidOf($json['record'])]];
        }

        if ($request['nsid'] === 'com.atproto.repo.uploadBlob') {
            return [200, ['blob' => ['$type' => 'blob', 'ref' => ['$link' => 'bafkrei' . substr(strtr(hash('sha256', $request['body']), '0189', 'abcd'), 0, 52)], 'mimeType' => 'image/jpeg', 'size' => strlen($request['body'])]]];
        }

        return [200, []];
    }

    /** A content id for the value, the same for the same value, in the shape the PDS would give. */
    private function cidOf(mixed $value): string
    {
        return 'bafyrei' . substr(strtr(hash('sha256', (string) json_encode($value)), '0189', 'abcd'), 0, 52);
    }

    /**
     * Change a post as stored, as somebody else on the site would while a sync waits for the PDS. The plugin's hooks see nothing: the sync
     * under test is the only one.
     */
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

    /** Read a post as stored, with no access check. */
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

    /** The sync service under test, from the container. */
    private function sync(): EntitySync
    {
        return Idno::container()->get(EntitySync::class);
    }

    /**
     * The bodies of the requests the fake PDS received for one XRPC method, in the order they came.
     *
     * @return list<array> the decoded JSON bodies
     */
    private function sent(string $method): array
    {
        return array_values(array_map(
            static fn (array $request): array => $request['json'],
            array_filter($this->requests, static fn (array $request): bool => $request['nsid'] === $method)
        ));
    }

    /** Make an unsaved status with the given body and extra properties, public and published. */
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

    /**
     * Save a post as a member would, with the plugin's hooks (once a test has registered them) seeing nothing: a test follows them on purpose,
     * not by chance.
     */
    private function store(Entity $entity, bool $overrideAccess = false): void
    {
        $enabled = Idno::site()->config()->atmosphere_enabled;
        Idno::site()->config()->atmosphere_enabled = false;
        try {
            $this->assertNotFalse($entity->save($overrideAccess));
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
        $posts = new PostSync($lookup, new PostSource(Idno::site()->config(), Idno::site()->language(), Idno::site()->plugins(), new NullLogger()), Idno::container()->get(\Idno\Storage\Files\FileStore::class));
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

            /** Builds the plugin list without the parent's setup. */
            public function __construct()
            {
            }

            /**
             * Say a plugin is on only when it is Video and the test turned video on.
             *
             * @param string $plugin the plugin's name
             * @return bool whether the plugin counts as enabled
             */
            public function get($plugin)
            {
                return $plugin === 'Video' && $this->videoOn;
            }
        };
        $source = new PostSource(Idno::site()->config(), Idno::site()->language(), $plugins, new NullLogger());
        $feed = new FeedSync($source);
        $client = new ATProtoClient(Main::getATProtoSessionForUser($this->user()));

        $this->assertNull($source->kind($video));
        $this->assertSame(PostSync::SKIPPED, $feed->sync($client, $video, Idno::container()->get(PendingRemovals::class)));
        $this->assertSame([], $this->requests, 'Nothing is written for a video while the plugin is off');

        $plugins->videoOn = true;
        $this->assertSame('video', $source->kind($video));
        $this->assertSame(PostSync::CREATED, $feed->sync($client, $video, Idno::container()->get(PendingRemovals::class)));

        $record = $this->sent('com.atproto.repo.putRecord')[0]['record'];
        $this->assertSame('co.idno.feed.video', $record['$type']);
        $this->assertSame([], self::$validator->validateRecord($record));
        $this->assertSame('at://did:plc:z72i7hdynmk6r22z27h6tvur/app.bsky.feed.post/3n2opitysuc2j', $record['videoRecord']);
    }

    /** An audio post whose file is replaced by a video goes on being written: the audio record is taken away and a video record is written. */
    public function testAnAudioPostWhoseFileBecomesAVideoIsWrittenAsAVideo(): void
    {
        $this->connect();
        $media = new \IdnoPlugins\Media\Media();
        $media->title = 'A recording';
        $media->body = '<p>Listen.</p>';
        $media->media_type = 'audio/mpeg';
        $media->attachments = [['url' => Idno::site()->config()->getDisplayURL() . 'file/0123456789abcdef0123456789abcdef/a.mp3', 'mime-type' => 'audio/mpeg', 'length' => 10]];
        $media->setAccess('PUBLIC');
        $media->setPublishStatus('published');
        $this->store($media);
        $this->sync()->sync($media);
        $audio = (string) $this->storedPost($media->getID())->standardsitesync_record_uri;
        $this->assertStringContainsString('/co.idno.feed.audio/', $audio);
        $this->assertTrue(\IdnoPlugins\Atmosphere\Service\EpisodeSync::hasRecord($this->storedPost($media->getID())), 'the audio post is an episode');

        $this->change($media->getID(), static function (Entity $post): void {
            $post->media_type = 'video/mp4';
            $post->attachments = [['url' => Idno::site()->config()->getDisplayURL() . 'file/0123456789abcdef0123456789abcdef/a.mp4', 'mime-type' => 'video/mp4', 'length' => 10]];
        });
        $this->requests = [];
        $this->sync()->sync($this->storedPost($media->getID()));

        $this->assertStringContainsString('/co.idno.feed.video/', (string) $this->storedPost($media->getID())->standardsitesync_record_uri);
        $deleted = array_column($this->sent('com.atproto.repo.deleteRecord'), 'collection');
        $this->assertContains('co.idno.feed.audio', $deleted, 'the audio record is taken away');
        $this->assertContains('live.voxport.podcast.episode', $deleted, 'a video is no episode of the series');
    }

    /**
     * A member who disconnects while a sync is waiting for the PDS stays disconnected: the sync does not write their old session back, and
     * writes nothing more.
     */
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

    /**
     * A post hidden by a ban whose removal failed is taken off the account by the queued retry alone: a banned member writes nothing that
     * would try it.
     */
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
        // The clock may tick between the try and this reading of it, so a pause may read a second short.
        $this->assertEqualsWithDelta([1200, 4800, 19200, 76800, 307200], $pauses, 2, 'twenty minutes after the first failed try, then four times as long each time');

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

    /**
     * With the Video plugin off, a video writes nothing new (not a record, not a document), and what was written while it was on is still
     * taken away when the video goes private.
     */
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

    /** A static page or a bookmark is not an article: nothing of it goes to the PDS, while an article is still written as its document. */
    public function testATypeThatIsNotWrittenWritesNothingWhileAnArticleStillWritesItsDocument(): void
    {
        $this->connect(true);
        $page = new \IdnoPlugins\StaticPages\StaticPage();
        $page->title = 'About';
        $page->body = '<p>About this site</p>';
        $bookmark = new \IdnoPlugins\Like\Like();
        $bookmark->body = 'https://example.org/read';
        $bookmark->likeof = 'https://example.org/read';
        $article = new \IdnoPlugins\Text\Entry();
        $article->title = 'An article';
        $article->body = '<p>Text</p>';
        foreach ([$page, $bookmark, $article] as $post) {
            $post->setAccess('PUBLIC');
            $post->setPublishStatus('published');
            $this->store($post, true);
        }

        foreach ([$page, $bookmark] as $post) {
            $this->assertFalse($this->sync()->shouldSync($post));
            $this->assertNull($this->sync()->actionFor($post));
            $this->assertFalse($this->sync()->sync($post));
        }
        $this->assertSame([], $this->requests, 'Nothing is written for a static page or a like');

        $this->assertSame('sync', $this->sync()->actionFor($article));
        $this->sync()->sync($article);
        $this->assertSame(['site.standard.publication', 'site.standard.document'], array_column($this->sent('com.atproto.repo.putRecord'), 'collection'));
    }

    /**
     * Catches: a member's articles naming a publication record that was never written to their account, unless they had pressed "Sync all my
     * posts".
     */
    public function testTheFirstDocumentWritesThePublicationItNamesAndLaterOnesDoNot(): void
    {
        $this->connect();
        $articles = [];
        foreach (['One', 'Two'] as $title) {
            $article = new \IdnoPlugins\Text\Entry();
            $article->title = $title;
            $article->body = '<p>Text</p>';
            $article->setAccess('PUBLIC');
            $article->setPublishStatus('published');
            $this->store($article, true);
            $articles[] = $article;
        }

        $this->sync()->sync($articles[0]);
        $this->sync()->sync($this->storedPost((string) $articles[1]->getID()));

        $this->assertSame(
            ['site.standard.publication', 'site.standard.document', 'site.standard.document'],
            array_column($this->sent('com.atproto.repo.putRecord'), 'collection')
        );
    }

    /** A like (a type that is not written) that got a document from an earlier version has it taken away the next time it is saved. */
    public function testATypeThatIsNotWrittenLosesTheDocumentItHadWhenSavedAgain(): void
    {
        $this->connect();
        $bookmark = new \IdnoPlugins\Like\Like();
        $bookmark->body = 'https://example.org/read';
        $bookmark->likeof = 'https://example.org/read';
        $bookmark->setAccess('PUBLIC');
        $bookmark->setPublishStatus('published');
        $this->store($bookmark);
        $rkey = (new ATProtoClient(Main::getATProtoSessionForUser($this->user())))->entityToRkey($bookmark);
        $bookmark->standardsitesync_uri = 'at://' . self::DID . '/site.standard.document/' . $rkey;
        $this->store($bookmark);

        $this->assertSame('unsync', $this->sync()->actionFor($bookmark));
        $this->sync()->handleQueued($bookmark);

        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertCount(1, $deletes);
        $this->assertSame('site.standard.document', $deletes[0]['collection']);
        $this->assertSame($rkey, $deletes[0]['rkey']);
        $this->assertSame([], $this->sent('com.atproto.repo.putRecord'));
        $this->assertFalse($this->sync()->hasRemoteRecord($this->storedPost($bookmark->getID())));
        $this->assertNull($this->sync()->actionFor($this->storedPost($bookmark->getID())), 'Nothing more is asked of it');
    }

    /** A stored file with the first bytes of a JPEG and the given size: what the site's file store holds for a picture. */
    private function storedPicture(string $name, int $size): string
    {
        $path = sys_get_temp_dir() . '/' . uniqid('picture', true) . '-' . $name;
        file_put_contents($path, "\xFF\xD8\xFF\xE0" . str_repeat('x', $size - 4));
        try {
            $file = \Idno\Entities\File::createFromFile($path, $name, 'image/jpeg', true);
        } finally {
            unlink($path);
        }
        $this->assertNotFalse($file);

        return (string) $file->file['_id'];
    }

    /**
     * A published photo post of a member.
     *
     * @param list<list<int>> $pictures one list per picture, holding the sizes in bytes of its stored files: the picture, then its thumbnails (large
     *     first), as the Photo plugin keeps them
     */
    private function photo(array $pictures, string $body = '<p>Shelves of <em>old</em> papers</p>'): \IdnoPlugins\Photo\Photo
    {
        $photo = new \IdnoPlugins\Photo\Photo();
        $photo->title = 'The archive reopens';
        $photo->body = $body;
        $labels = ['large', 'medium', 'small'];
        foreach ($pictures as $n => $sizes) {
            $name = 'picture' . $n . '.jpg';
            $original = \Idno\Entities\File::getByID($this->storedPicture($name, array_shift($sizes)));
            $photo->attachFile($original, true);
            foreach ($sizes as $i => $size) {
                $thumbs = $photo->{'thumbs_' . $labels[$i]} ?: [];
                $thumbs[$name] = ['id' => $this->storedPicture('thumb' . $n . $i . '.jpg', $size), 'name' => 'thumb.jpg'];
                $photo->{'thumbs_' . $labels[$i]} = $thumbs;
            }
        }
        // (each picture described by its author, as the photo form keeps it)
        $photo->attachments = array_map(static fn (array $attachment): array => $attachment + ['alt' => 'Shelves of old papers'], $photo->attachments);
        $photo->setAccess('PUBLIC');
        $photo->setPublishStatus('published');
        $this->store($photo);

        return $photo;
    }

    /**
     * A photo is written as a photo record, and for a member who chose Bluesky as a post whose pictures were uploaded from the site's own
     * files: a picture too large for a post goes as its largest thumbnail that fits.
     */
    public function testAPhotoIsWrittenAsAPhotoRecordAndAsABlueskyPostWithItsPicturesUploaded(): void
    {
        $this->connect(true);
        $photo = $this->photo([[2500000, 900000, 400000, 100000], [30000]]);

        $this->assertTrue($this->sync()->sync($photo));

        $uploads = array_column(array_filter($this->requests, static fn (array $request): bool => $request['nsid'] === 'com.atproto.repo.uploadBlob'), 'body');
        $this->assertSame([900000, 30000], array_map('strlen', $uploads), 'The files came from the file store: the thumbnail that fits, and the small picture as it is');
        foreach ($this->requests as $request) {
            $this->assertStringNotContainsString('/file/', $request['url'], 'The site is not asked for its own pictures');
        }

        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame(['app.bsky.feed.post', 'co.idno.feed.photo'], array_column($puts, 'collection'));
        foreach ($puts as $put) {
            $this->assertSame([], self::$validator->validateRecord($put['record']));
        }
        $images = $puts[0]['record']['embed']['images'];
        $this->assertSame('app.bsky.embed.images', $puts[0]['record']['embed']['$type']);
        $this->assertCount(2, $images);
        $this->assertSame('Shelves of old papers', $images[0]['alt']);
        $this->assertSame("The archive reopens\n\nShelves of old papers", $puts[0]['record']['text']);
        $this->assertCount(2, $puts[1]['record']['images']);
        $this->assertSame('Shelves of old papers', $puts[1]['record']['images'][1]['alt']);
        $this->assertSame(900000, $images[0]['image']['size']);
        $this->assertSame(30000, $images[1]['image']['size']);
        $this->assertStringContainsString('/co.idno.feed.photo/', $photo->standardsitesync_record_uri);

        // Nothing changed: nothing is uploaded or written again
        $this->requests = [];
        $this->assertFalse($this->sync()->sync($photo));
        $this->assertSame([], $this->requests);
    }

    /** A photo whose only file is too large for a post, with no smaller thumbnail, still reaches Bluesky, as a card for its page. */
    public function testAPhotoWhosePictureCannotBeUploadedIsStillAPostWithACard(): void
    {
        $this->connect(true);
        $photo = $this->photo([[2500000]]);

        $this->assertTrue($this->sync()->sync($photo));

        $this->assertSame([], $this->sent('com.atproto.repo.uploadBlob'));
        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame(['app.bsky.feed.post', 'co.idno.feed.photo'], array_column($puts, 'collection'));
        $this->assertSame([], self::$validator->validateRecord($puts[0]['record']));
        $this->assertSame('app.bsky.embed.external', $puts[0]['record']['embed']['$type']);
        $this->assertSame($photo->getURL(), $puts[0]['record']['embed']['external']['uri']);
    }

    /** A photo that an earlier version wrote as a document loses that document when it is next synced, and a backfill does not take it for done. */
    public function testAPhotoThatHadADocumentFromBeforeLosesItWhenSynced(): void
    {
        $this->connect();
        $photo = $this->photo([[30000]]);
        $rkey = (new ATProtoClient(Main::getATProtoSessionForUser($this->user())))->entityToRkey($photo);
        $photo->standardsitesync_uri = 'at://' . self::DID . '/site.standard.document/' . $rkey;
        $this->store($photo);

        $this->sync()->handleBackfill((string) $photo->getID());

        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertCount(1, $deletes);
        $this->assertSame('site.standard.document', $deletes[0]['collection']);
        $this->assertSame($rkey, $deletes[0]['rkey']);
        $this->assertSame(['co.idno.feed.photo'], array_column($this->sent('com.atproto.repo.putRecord'), 'collection'));
        $stored = $this->storedPost($photo->getID());
        $this->assertEmpty($stored->standardsitesync_uri);
        $this->assertNotEmpty($stored->standardsitesync_record_uri);
    }

    /** A document that the PDS would not take away is kept to try again, and the photo is still written. */
    public function testADocumentOfAPhotoThatCannotBeRemovedNowIsKeptToTryAgain(): void
    {
        $this->connect();
        $photo = $this->photo([[30000]]);
        $photo->standardsitesync_uri = 'at://' . self::DID . '/site.standard.document/' . $photo->getID();
        $this->store($photo);
        $this->answers['com.atproto.repo.deleteRecord'] = fn (): array => [500, ['error' => 'InternalServerError']];

        $this->assertTrue($this->sync()->sync($photo));

        $this->assertSame(['co.idno.feed.photo'], array_column($this->sent('com.atproto.repo.putRecord'), 'collection'));
        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $this->assertSame(1, PendingRemovals::count($member));
        $this->assertSame('site.standard.document', $member->standardsitesync_pending_removals[0]['collection']);
        $this->assertEmpty($this->storedPost($photo->getID())->standardsitesync_uri);
    }

    /**
     * A content type's photo pictures are checked: only pictures of a kind Bluesky shows and with a web address are written, at most four (a
     * photo whose stored type is image/jpg or image/pjpeg keeps its picture), and a photo with none is written as a document, not lost.
     */
    public function testThePicturesAContentTypeNamesAreCheckedAndAPhotoWithNoneIsWrittenAsADocument(): void
    {
        $this->connect();
        $post = new SaysItIsAPost();
        $post->setAccess('PUBLIC');
        $post->setPublishStatus('published');
        $this->store($post);
        $sources = new PostSource(Idno::site()->config(), Idno::site()->language(), Idno::site()->plugins(), new NullLogger());
        $good = static fn (int $n): array => ['url' => 'https://elsewhere.example/file/' . $n . '/a.jpg', 'type' => 'image/jpeg', 'alt' => "  <b>Shelf</b>\n number $n ", 'file' => 'f' . $n];

        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'photo'] + $source + ['images' => [
            ['url' => 'javascript:alert(1)', 'type' => 'image/jpeg'],
            ['url' => 'https://elsewhere.example/a.svg', 'type' => 'image/svg+xml'],
            'not a picture',
            $good(1), $good(2), $good(3), $good(4), $good(5),
        ]];
        $source = $sources->source($post);
        $this->assertSame(['f1', 'f2', 'f3', 'f4'], array_column($source['images'], 'file'));
        $this->assertSame('Shelf number 1', $source['images'][0]['alt']);

        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'photo', 'images' => [['url' => 'javascript:alert(1)', 'type' => 'image/jpeg'], ['url' => 'https://elsewhere.example/a.gif', 'type' => 'text/html']]];
        $this->assertSame('document', $sources->source($post)['kind']);
        $this->assertFalse($sources->isUnknown($post));
        $this->assertTrue($this->sync()->shouldSync($post), 'a photo with no usable picture is still a post that is written');

        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'photo', 'images' => [
            ['url' => 'https://elsewhere.example/a.jpg', 'type' => 'image/jpg'],
            ['url' => 'https://elsewhere.example/b.jpg', 'type' => 'IMAGE/PJPEG'],
        ]];
        $source = $sources->source($post);
        $this->assertSame('photo', $source['kind']);
        $this->assertSame(['image/jpeg', 'image/jpeg'], array_column($source['images'], 'type'));
    }

    /** A content type from a third-party plugin that says it is a status update is written as one, and cannot point the record at another address. */
    public function testAContentTypeCanBeWrittenAsAStatusButCannotChangeTheRecordsAddress(): void
    {
        $this->connect();
        $post = new SaysItIsAPost();
        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'status', 'text' => 'Said by a plugin', 'url' => 'https://elsewhere.example/phish', 'created' => 1];
        $post->setAccess('PUBLIC');
        $post->setPublishStatus('published');
        $this->store($post);

        $this->assertTrue($this->sync()->sync($post));

        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame(['co.idno.feed.status'], array_column($puts, 'collection'));
        $this->assertSame([], self::$validator->validateRecord($puts[0]['record']));
        $this->assertSame('Said by a plugin', $puts[0]['record']['text']);
        $this->assertSame($post->getURL(), $puts[0]['record']['url']);
    }

    /**
     * Catches: a plugin that names its own collection getting nothing written, a second record on each edit, a record left behind when the post is
     * deleted, or a plugin writing into a collection the site manages itself.
     */
    public function testAContentTypeWritesARecordOfItsOwnLexiconAndItIsReplacedAndRemovedWithThePost(): void
    {
        $this->connect(true);
        $post = new SaysItIsAPost();
        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'record', 'collection' => 'example.poetry.poem', 'record' => ['title' => 'Roses', 'lines' => ['Red', 'Blue'], 'createdAt' => $source['created_at']]];
        $post->setAccess('PUBLIC');
        $post->setPublishStatus('published');
        $this->store($post);

        $this->assertSame('sync', $this->sync()->actionFor($post));
        $this->assertTrue($this->sync()->sync($post));
        $puts = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame(['example.poetry.poem'], array_column($puts, 'collection'), 'one record, in the plugin\'s collection, and no Bluesky post');
        $this->assertSame('example.poetry.poem', $puts[0]['record']['$type']);
        $this->assertSame(['Red', 'Blue'], $puts[0]['record']['lines']);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.000Z\z/', $puts[0]['record']['createdAt']);
        $stored = $this->storedPost($post->getID());
        $this->assertSame('at://' . self::DID . '/example.poetry.poem/' . $puts[0]['rkey'], $stored->atmosphere_record_uri);

        // Written again unchanged: nothing is sent. Changed: the same key, against the version written.
        $this->requests = [];
        $this->assertFalse($this->sync()->sync($stored));
        $this->assertSame([], $this->sent('com.atproto.repo.putRecord'));
        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'record', 'collection' => 'example.poetry.poem', 'record' => ['title' => 'Violets']];
        $this->assertTrue($this->sync()->sync($stored));
        $edit = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame($puts[0]['rkey'], $edit[0]['rkey']);
        $this->assertSame($this->cidOf($puts[0]['record']), $edit[0]['swapRecord']);

        $this->requests = [];
        $this->assertTrue($this->sync()->remove($this->storedPost($post->getID()), true));
        $deletes = $this->sent('com.atproto.repo.deleteRecord');
        $this->assertSame([['example.poetry.poem', $puts[0]['rkey']]], array_map(static fn (array $delete): array => [$delete['collection'], $delete['rkey']], $deletes));
        $this->assertFalse($this->sync()->hasRemoteRecord($this->storedPost($post->getID())));

        // A collection the site writes itself, or the protocol's own, is not a plugin's to name
        foreach (['app.bsky.feed.post', 'site.standard.document', 'com.atproto.lexicon.schema', 'not a name'] as $collection) {
            $this->requests = [];
            SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'record', 'collection' => $collection, 'record' => ['text' => 'Hello']];
            $this->assertNull($this->sync()->actionFor($this->storedPost($post->getID())), $collection);
            $this->assertFalse($this->sync()->sync($this->storedPost($post->getID())), $collection);
            $this->assertSame([], $this->requests, $collection);
        }
    }

    /**
     * Catches: an RSVP that never reaches the member's account because it was synced before its event was (the queue and the backfill give no
     * order), and an RSVP to an event visitors cannot see giving that event away.
     */
    public function testAnRsvpSyncedBeforeItsEventWritesTheEventFirst(): void
    {
        $this->connect();
        $event = new \IdnoPlugins\Event\Event();
        $event->setAccess('PUBLIC');
        $event->setPublishStatus('published');
        $event->title = 'Seed swap';
        $event->body = '<p>Bring seeds.</p>';
        $event->starttime = '2027-03-01 10:00';
        $event->timezone = 'UTC';
        $this->store($event);
        $rsvp = new \IdnoPlugins\Event\RSVP();
        $rsvp->setAccess('PUBLIC');
        $rsvp->setPublishStatus('published');
        $rsvp->rsvp = 'yes';
        $rsvp->inreplyto = $event->getURL();
        $this->store($rsvp);

        $this->assertTrue($this->sync()->sync($rsvp));

        $written = $this->sent('com.atproto.repo.putRecord');
        $this->assertSame(['community.lexicon.calendar.event', 'community.lexicon.calendar.rsvp'], array_column($written, 'collection'));
        $this->assertSame('at://' . self::DID . '/community.lexicon.calendar.event/' . $written[0]['rkey'], $written[1]['record']['subject']['uri']);
        $this->assertTrue(\IdnoPlugins\Atmosphere\Service\RecordSync::hasRecord($this->storedPost($event->getID())), 'the event remembers its record');

        // An event only its owner may see is not written for the sake of an answer to it
        $this->requests = [];
        $hidden = new \IdnoPlugins\Event\Event();
        $hidden->setAccess($this->user()->getID());
        $hidden->setPublishStatus('published');
        $hidden->title = 'Private supper';
        $hidden->body = '<p>Just us.</p>';
        $hidden->starttime = '2027-03-02 19:00';
        $hidden->timezone = 'UTC';
        $this->store($hidden);
        $answer = new \IdnoPlugins\Event\RSVP();
        $answer->setAccess('PUBLIC');
        $answer->setPublishStatus('published');
        $answer->rsvp = 'yes';
        $answer->inreplyto = $hidden->getURL();
        $this->store($answer);

        $this->assertFalse($this->sync()->sync($answer));
        $this->assertSame([], $this->sent('com.atproto.repo.putRecord'));
    }

    /**
     * Catches: an event, an RSVP, a bookmark or a check-in written as something calendar and bookmark apps cannot read (a record that does not fit
     * the published lexicon), an RSVP that points at nothing, and a protected check-in giving its place away.
     */
    public function testEventsRsvpsBookmarksAndCheckInsAreWrittenInTheSharedLexicons(): void
    {
        $this->connect(true);
        $public = static function (Entity $entity): Entity {
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('published');

            return $entity;
        };

        $event = $public(new \IdnoPlugins\Event\Event());
        $event->title = 'Garden <party>';
        $event->summary = 'Bring a plant';
        $event->body = '<p>At the <em>allotment</em>.</p>';
        $event->location = 'The allotment, Gate 3';
        $event->starttime = '2027-06-01 18:00';
        $event->endtime = '2027-06-01 20:00';
        $event->timezone = 'Europe/London';
        $this->store($event);

        $rsvp = $public(new \IdnoPlugins\Event\RSVP());
        $rsvp->rsvp = 'maybe';
        $rsvp->inreplyto = $event->getURL();
        $rsvp->body = 'If it is dry';
        $this->store($rsvp);

        $this->assertTrue($this->sync()->sync($event));
        $written = $this->sent('com.atproto.repo.putRecord')[0];
        $this->assertSame('community.lexicon.calendar.event', $written['collection']);
        $this->assertSame([], self::$validator->validateRecord($written['record']));
        $this->assertSame('Garden <party>', $written['record']['name']);
        $this->assertSame('2027-06-01T17:00:00.000Z', $written['record']['startsAt'], 'the start, from the event\'s own time zone');
        $this->assertSame('2027-06-01T19:00:00.000Z', $written['record']['endsAt']);
        $this->assertSame("Bring a plant\n\nAt the allotment.", $written['record']['description']);
        $this->assertSame($event->getURL(), $written['record']['uris'][0]['uri']);
        $this->assertSame('The allotment, Gate 3', $written['record']['locations'][0]['name'], 'the place in words is carried');

        $this->requests = [];
        $this->assertTrue($this->sync()->sync($this->storedPost($rsvp->getID())));
        $answer = $this->sent('com.atproto.repo.putRecord')[0];
        $this->assertSame('community.lexicon.calendar.rsvp', $answer['collection']);
        $this->assertSame([], self::$validator->validateRecord($answer['record']));
        $this->assertSame('community.lexicon.calendar.rsvp#interested', $answer['record']['status']);
        $this->assertSame(
            ['uri' => 'at://' . self::DID . '/community.lexicon.calendar.event/' . $written['rkey'], 'cid' => $this->cidOf($written['record'])],
            $answer['record']['subject'],
            'the answer points at the record of the event'
        );

        $this->requests = [];
        $bookmark = $public(new \IdnoPlugins\Like\Like());
        $bookmark->body = 'https://example.org/read';
        $bookmark->tags = ['reading', '#gardens'];
        $this->store($bookmark);
        $this->assertTrue($this->sync()->sync($bookmark));
        $kept = $this->sent('com.atproto.repo.putRecord')[0];
        $this->assertSame('community.lexicon.bookmarks.bookmark', $kept['collection']);
        $this->assertSame([], self::$validator->validateRecord($kept['record']));
        $this->assertSame('https://example.org/read', $kept['record']['subject']);
        $this->assertSame(['reading', 'gardens'], $kept['record']['tags']);

        $this->requests = [];
        $checkin = $public(new \IdnoPlugins\Checkin\Checkin());
        $checkin->body = 'Coffee';
        $checkin->placename = 'Secret Cafe';
        $checkin->address = '1 Hidden Lane';
        $checkin->lat = '51.5007';
        $checkin->long = '-0.1246';
        $checkin->anonymity = 'Yes';
        $this->store($checkin);
        $this->assertTrue($this->sync()->sync($checkin));
        $place = $this->sent('com.atproto.repo.putRecord')[0];
        $this->assertSame('co.idno.feed.checkin', $place['collection']);
        $this->assertSame([], self::$validator->validateRecord($place['record']));
        $this->assertStringNotContainsString('Secret Cafe', json_encode($place['record']), 'a protected place is not named');
        $this->assertStringNotContainsString('Hidden Lane', json_encode($place['record']));
        $this->assertNotSame('51.5007', $place['record']['location']['latitude'], 'and its position is the inexact one');

        $this->assertSame([], $this->sent('com.atproto.repo.uploadBlob'));
        $this->assertNotContains('app.bsky.feed.post', array_column($this->requests, 'collection'));
    }

    /**
     * Catches: a check-in whose place was protected staying inexact on the member's account for good, because nothing writes the record again when
     * the protection ends; and a post that will not change being written twice for nothing.
     */
    /** A long check-in note used to be cut at 3,000 characters on the AT Protocol, where a status update of the same length was kept whole. */
    public function testACheckInKeepsAsMuchTextAsAStatusUpdate(): void
    {
        $this->connect();
        $checkin = new \IdnoPlugins\Checkin\Checkin();
        $checkin->setAccess('PUBLIC');
        $checkin->setPublishStatus('published');
        $checkin->placename = 'Town Hall';
        $checkin->lat = '51.5';
        $checkin->long = '-0.12';
        $checkin->body = str_repeat('a long walk ', 1000);
        $this->store($checkin);

        $this->assertTrue($this->sync()->sync($checkin));
        $this->assertSame(substr(trim($checkin->body), 0, 10000), $this->sent('com.atproto.repo.putRecord')[0]['record']['text'], 'the 12,000 characters are cut at the 10,000 a status update is');
    }

    public function testAProtectedCheckInSaysWhenItsRecordIsToBeWrittenAgain(): void
    {
        $this->connect();
        $checkin = new \IdnoPlugins\Checkin\Checkin();
        $checkin->setAccess('PUBLIC');
        $checkin->setPublishStatus('published');
        $checkin->placename = 'Secret Cafe';
        $checkin->lat = '51.5007';
        $checkin->long = '-0.1246';
        $checkin->anonymity = 'Yes';
        $this->store($checkin);

        $this->assertSame((int) $checkin->created + \IdnoPlugins\Checkin\Checkin::PROTECTED_FOR, $this->sync()->changesAt($checkin));

        // Once the protection is over the record written is the last one: with the place, and nothing more to come
        $checkin->created = time() - \IdnoPlugins\Checkin\Checkin::PROTECTED_FOR - 60;
        $this->assertNull($this->sync()->changesAt($checkin));
        $this->assertTrue($this->sync()->sync($checkin));
        $this->assertSame('Secret Cafe', $this->sent('com.atproto.repo.putRecord')[0]['record']['location']['name']);

        $open = new \IdnoPlugins\Checkin\Checkin();
        $open->setAccess('PUBLIC');
        $open->setPublishStatus('published');
        $open->placename = 'Town Hall';
        $open->lat = '51.5';
        $open->long = '-0.12';
        $this->store($open);
        $this->assertNull($this->sync()->changesAt($open));
    }

    /**
     * A content type that answers with a kind nobody knows, or something that is not an array of values, or throws, writes nothing and breaks
     * nothing.
     */
    public function testAContentTypeThatAnswersBadlyWritesNothingAndDoesNotThrow(): void
    {
        $this->connect(true);
        $post = new SaysItIsAPost();
        $post->setAccess('PUBLIC');
        $post->setPublishStatus('published');
        $this->store($post);

        foreach ([
            static fn (array $source): array => ['kind' => 'poem', 'text' => 'Roses'],
            static fn (array $source): array => ['text' => 'No kind'],
            static fn (array $source): array => ['kind' => ['status']],
            static function (array $source): array {
                throw new \RuntimeException('Broken');
            },
        ] as $gives) {
            SaysItIsAPost::$gives = $gives;
            $this->assertFalse($this->sync()->shouldSync($post));
            $this->assertFalse($this->sync()->sync($post));
        }
        $this->assertSame([], $this->requests);
    }

    /**
     * A content type that fails while answering (throws, or gives no usable kind) leaves a post that already has its records alone: nothing is
     * deleted, nothing is written, and a removal waiting for the post is kept and not tried.
     */
    public function testAContentTypeThatFailsWhileAnsweringKeepsTheRecordsItHad(): void
    {
        $this->connect(true);
        $post = new SaysItIsAPost();
        SaysItIsAPost::$gives = static fn (array $source): array => ['kind' => 'status', 'text' => 'Written before'];
        $post->setAccess('PUBLIC');
        $post->setPublishStatus('published');
        $this->store($post);
        $this->assertTrue($this->sync()->sync($post));
        $before = $this->storedPost($post->getID());
        $fields = [];
        foreach (array_merge(\IdnoPlugins\Atmosphere\Service\FeedSync::FIELDS, PostSync::FIELDS) as $field) {
            $fields[$field] = $before->$field;
        }
        $this->assertNotEmpty($fields['standardsitesync_record_uri']);
        $this->assertNotEmpty($fields['standardsitesync_post_uri']);

        $member = \Idno\Entities\User::getByID($this->user()->getID());
        $member->standardsitesync_pending_removals = [[
            'did' => self::DID, 'collection' => 'co.idno.feed.status', 'rkey' => Tid::forEntity(1700000000, 'abc'),
            'entity' => (string) $post->getID(), 'tries' => 0, 'at' => time(), 'after' => time() - 1,
        ]];
        $member->save(true);
        $this->requests = [];

        foreach ([
            static function (array $source): array {
                throw new \RuntimeException('Broken');
            },
            static fn (array $source): array => ['kind' => 'poem', 'text' => 'Roses'],
            static fn (array $source): array => ['text' => 'No kind'],
        ] as $gives) {
            SaysItIsAPost::$gives = $gives;
            $this->assertNull($this->sync()->actionFor($post));
            $this->sync()->handleQueued($post);
            $this->sync()->handleQueued($this->storedPost($post->getID()));

            $member = \Idno\Entities\User::getByID($this->user()->getID());
            $removals = Idno::container()->get(PendingRemovals::class);
            $this->assertSame(1, $removals->drain($member, new ATProtoClient(Main::getATProtoSessionForUser($member)), false, $this->sync()->liveCheck()));
            $this->assertSame(1, PendingRemovals::count(\Idno\Entities\User::getByID($this->user()->getID())), 'the waiting removal is neither run nor dropped');
        }

        $this->assertSame([], $this->sent('com.atproto.repo.deleteRecord'));
        $this->assertSame([], $this->sent('com.atproto.repo.putRecord'));
        $after = $this->storedPost($post->getID());
        foreach ($fields as $field => $value) {
            $this->assertSame($value, $after->$field, $field . ' is kept');
        }
    }
}

/**
 * A content type as a third-party plugin might write one: what it is written as is set by the test.
 */
final class SaysItIsAPost extends Entity
{
    /** @var \Closure(array): mixed */
    public static \Closure $gives;

    /**
     * The activity type this content type claims for itself.
     *
     * @return string the type name
     */
    public function getActivityStreamsObjectType()
    {
        return 'note';
    }

    /**
     * Gives the source the test set in `$gives`.
     *
     * @param array $source the source the plugin built for the post
     * @return array|null what the test wants the plugin to see, or null for no record
     */
    public function asAtProtoSource(array $source): ?array
    {
        return (self::$gives)($source);
    }
}
