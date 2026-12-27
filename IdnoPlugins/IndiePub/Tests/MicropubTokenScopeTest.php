<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Tests;

use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\IndiePub\Service\Grant;
use IdnoPlugins\IndiePub\Service\Tokens;

/**
 * A member approves an IndieAuth client for a scope, and the access token is stored with it. The Micropub endpoint holds a token to that scope: a
 * client approved to sign in ("profile") must not be able to publish, delete or upload as the member.
 *
 * These tests ask the endpoint over HTTP, so they need the site to be running (see IDNO_DOMAIN / IDNO_PORT).
 */
final class MicropubTokenScopeTest extends \Tests\IdnoTestCase
{

    private static ?User $member = null;

    /// Access tokens of the test user, by the name of what they were approved for
    /** @var array<string, string> */
    private static array $tokens = [];

    /** @var list<object> */
    private array $toDelete = [];

    /**
     * Creates the test member and issues them access tokens approved for each scope, plus one with no scope stored.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $user = new User();
        $user->handle = 'micropubscope' . substr(md5(rand() . microtime(true)), 0, 8);
        $user->email = $user->handle . '@example.com';
        $user->setPassword(bin2hex(random_bytes(12)));
        $user->setTitle('Micropub Scope Test User');
        $user->save(true);

        $tokens = Idno::container()->get(Tokens::class);
        foreach (['profile' => 'profile email', 'draft' => 'draft', 'create' => 'create', 'post' => 'post', 'update' => 'update', 'delete' => 'delete', 'media' => 'media', 'empty' => ''] as $name => $scope) {
            static::$tokens[$name] = $tokens->issue($user, new Grant((string) $user->getID(), 'http://client.example.com/', 'http://client.example.com/callback', $scope));
        }
        // A token as the earliest versions stored it, with no scope at all
        static::$tokens['none'] = $tokens->issue($user, new Grant((string) $user->getID(), 'http://client.example.com/', 'http://client.example.com/callback', 'create'));
        $stored = $user->indieauth_tokens;
        unset($stored[static::$tokens['none']]['scope']);
        $user->indieauth_tokens = $stored;
        $user->save(true);

        static::$member = $user;
    }

    /**
     * Deletes the test member.
     */
    public static function tearDownAfterClass(): void
    {
        if (static::$member) {
            static::$member->delete();
            static::$member = null;
        }
        parent::tearDownAfterClass();
    }

    /**
     * Skips the test when the IndiePub and Status plugins are not both enabled.
     */
    protected function setUp(): void
    {
        if (!Idno::site()->plugins()->get('IndiePub') || !Idno::site()->plugins()->get('Status')) {
            $this->markTestSkipped('The IndiePub and Status plugins are not both enabled.');
        }
    }

    /**
     * Deletes the test member's statuses and the entities the test made.
     */
    protected function tearDown(): void
    {
        $old = $this->swapUser(static::$member);
        foreach (array_merge($this->toDelete, $this->statuses()) as $entity) {
            $entity->delete();
        }
        $this->toDelete = [];
        $this->swapUser($old);
    }

    // A client approved only to sign in, or for a scope the endpoint cannot act on, must not publish, annotate, delete, upload or learn the member's syndication
    // accounts: nothing of the request is stored.
    public function testATokenWithoutAMicropubWriteScopeChangesNothing(): void
    {
        foreach (['profile', 'draft'] as $name) {
            $marker = $this->marker();
            $this->assertRefusedForScope($this->micropub($name, ['h' => 'entry', 'content' => $marker]), "$name: create");
            $this->assertFalse($this->statusExists($marker), "A token approved for \"$name\" must not publish.");

            $marker = $this->marker();
            $body = json_encode(['type' => ['h-entry'], 'properties' => ['content' => [$marker]]]);
            $this->assertRefusedForScope($this->micropub($name, (string) $body, ['Content-Type: application/json']), "$name: create from JSON");
            $this->assertFalse($this->statusExists($marker), "A token approved for \"$name\" must not publish from JSON.");

            $status = $this->createStatus();
            $posts = count($this->statuses());
            $this->assertRefusedForScope($this->micropub($name, $this->like($status)), "$name: annotation");
            $this->assertRefusedForScope($this->micropub($name, ['action' => 'delete', 'url' => $status->getUUID()]), "$name: delete");
            $kept = \IdnoPlugins\Status\Status::getByID($status->getID());
            $this->assertNotEmpty($kept, "A token approved for \"$name\" must not delete.");
            $this->assertCount(0, $kept->getAllAnnotations(), "A token approved for \"$name\" must not annotate.");
            $this->assertCount($posts, $this->statuses(), "A token approved for \"$name\" must not add or remove a post.");

            $files = $this->storedFiles();
            $this->assertRefusedForScope($this->upload($name), "$name: upload");
            $this->assertSame($files, $this->storedFiles(), "A token approved for \"$name\" must not store a file.");
        }

        $this->assertRefusedForScope($this->micropub('profile', null, [], 'GET', '?q=config'), 'profile: q=config');
    }

    // A client approved to publish must not be able to delete the member's posts.
    public function testACreateTokenCreatesAndDoesNotDelete(): void
    {
        foreach (['create', 'post'] as $name) {
            $marker = $this->marker();
            $created = $this->micropub($name, ['h' => 'entry', 'content' => $marker]);

            $this->assertEquals(201, $created['status'], "A token approved for \"$name\" should publish.");
            $this->assertTrue($this->statusExists($marker));

            $status = $this->createStatus();
            // (the request that the sign-in-only client is refused is a complete one: it is stored for this token)
            $this->assertEquals(204, $this->micropub($name, $this->like($status))['status'], "A token approved for \"$name\" should annotate.");
            $this->assertCount(1, \IdnoPlugins\Status\Status::getByID($status->getID())->getAllAnnotations());
            $this->assertRefusedForScope($this->micropub($name, ['action' => 'delete', 'url' => $status->getUUID()]), "$name: delete");
            $this->assertNotEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()), "A token approved for \"$name\" must not delete.");
        }
    }

    // A client approved to delete must be able to, and must not publish with that approval.
    public function testADeleteTokenDeletesAndDoesNotCreate(): void
    {
        $status = $this->createStatus();
        $deleted = $this->micropub('delete', ['action' => 'delete', 'url' => $status->getUUID()]);

        $this->assertEquals(204, $deleted['status']);
        $this->assertEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()));

        $marker = $this->marker();
        $this->assertRefusedForScope($this->micropub('delete', ['h' => 'entry', 'content' => $marker]), 'delete: create');
        $this->assertFalse($this->statusExists($marker));
    }

    /** Catches: a member unable to delete their own post through Micropub once owners are ids, or able to delete someone else's. */
    public function testMicropubDeletesItsOwnPostHeldByRecordIdAndRefusesAnothers(): void
    {
        $other = new User();
        $other->handle = 'micropubother' . substr(md5(rand() . microtime(true)), 0, 8);
        $other->email = $other->handle . '@example.com';
        $other->setPassword(bin2hex(random_bytes(12)));
        $other->save(true);
        try {
            static::$tokens['other'] = Idno::container()->get(Tokens::class)->issue($other, new Grant((string) $other->getID(), 'http://client.example.com/', 'http://client.example.com/callback', 'delete'));
            // (a member of the post's group with write access passes canEdit() though they are not the owner, so only the owner check refuses them)
            $old = $this->swapUser(static::$member);
            $group = new \Idno\Entities\AccessGroup();
            $group->setOwner(static::$member);
            $group->save(true);
            $group->read = [static::$member->getID(), $other->getID()];
            $group->write = [static::$member->getID(), $other->getID()];
            $group->save(true);
            $this->swapUser($old);
            $status = $this->createStatus();
            $status->access = $group->getID();
            $status->owner = static::$member->getID();
            $this->assertNotEmpty($status->save(true));
            $this->toDelete[] = $group;

            $refused = $this->micropub('other', ['action' => 'delete', 'url' => $status->getUUID()]);
            $this->assertEquals(403, $refused['status'], 'a member of the group with write access who is not the owner is refused');
            $old = $this->swapUser(static::$member);
            $this->assertNotEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()), 'and the post stays');
            $this->swapUser($old);

            $this->assertEquals(204, $this->micropub('delete', ['action' => 'delete', 'url' => $status->getUUID()])['status'], 'the owner deletes it');
            $old = $this->swapUser(static::$member);
            $this->assertEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()));
            $this->swapUser($old);
        } finally {
            $other->delete();
        }
    }

    // The endpoint has no update or undelete: a token without the scope is told it lacks the scope, and one with it is told the action is not there, as before.
    public function testUpdateAndUndeleteAskForTheirScopeFirst(): void
    {
        $status = $this->createStatus();
        $update = ['action' => 'update', 'url' => $status->getUUID(), 'replace' => ['content' => ['changed']]];

        $this->assertRefusedForScope($this->micropub('create', $update), 'create: update');
        $this->assertRefusedForScope($this->micropub('create', ['action' => 'undelete', 'url' => $status->getUUID()]), 'create: undelete');
        $this->assertEquals(501, $this->micropub('update', $update)['status']);
        $this->assertEquals(501, $this->micropub('delete', ['action' => 'undelete', 'url' => $status->getUUID()])['status']);
    }

    // A file is taken from a client approved for media or to publish, and from no other.
    public function testTheMediaEndpointTakesMediaOrCreate(): void
    {
        foreach (['media', 'create', 'post'] as $name) {
            $upload = $this->upload($name);

            $this->assertEquals(201, $upload['status'], "A token approved for \"$name\" should upload a file.");
            $this->assertMatchesRegularExpression('#^Location: \S+/file/([0-9a-f]+)#mi', $upload['headers']);
            $this->deleteUploaded($upload);
        }

        $marker = $this->marker();
        $this->assertRefusedForScope($this->micropub('media', ['h' => 'entry', 'content' => $marker]), 'media: create');
        $this->assertFalse($this->statusExists($marker), 'A token approved for media must not publish.');
    }

    // A client asks what the endpoint can do before it posts: any Micropub scope is enough.
    public function testAQueryIsAnsweredForAnyMicropubScope(): void
    {
        foreach (['create', 'draft'] as $name) {
            $config = $this->micropub($name, null, [], 'GET', '?q=config');

            $this->assertEquals(200, $config['status'], "A token approved for \"$name\" should be told the configuration.");
            $this->assertArrayHasKey('media-endpoint', (array) json_decode($config['body'], true));
        }
    }

    // Clients approved before the scope was checked must not stop working: a token stored with no scope, or an empty one, does what every token did.
    public function testATokenStoredWithNoScopeKeepsWorking(): void
    {
        foreach (['none', 'empty'] as $name) {
            $marker = $this->marker();
            $created = $this->micropub($name, ['h' => 'entry', 'content' => $marker]);

            $this->assertEquals(201, $created['status'], "$name: create");
            $this->assertTrue($this->statusExists($marker));

            $status = $this->createStatus();
            $this->assertEquals(204, $this->micropub($name, ['action' => 'delete', 'url' => $status->getUUID()])['status'], "$name: delete");

            $upload = $this->upload($name);
            $this->assertEquals(201, $upload['status'], "$name: upload");
            $this->deleteUploaded($upload);

            $this->assertEquals(200, $this->micropub($name, null, [], 'GET', '?q=config')['status'], "$name: q=config");
        }
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function assertRefusedForScope(array $result, string $what): void
    {
        $this->assertEquals(403, $result['status'], $what);
        $this->assertEquals('insufficient_scope', json_decode($result['body'], true)['error'] ?? null, $what);
    }

    /**
     * Ask the Micropub endpoint with one of the test user's tokens
     */
    private function micropub(string $token, array|string|null $body, array $headers = [], string $method = 'POST', string $query = ''): array
    {
        $headers[] = 'Authorization: Bearer ' . static::$tokens[$token];

        return $this->request($method, 'micropub/endpoint' . $query, $body, $headers);
    }

    /**
     * Send a small picture to the media endpoint
     */
    private function upload(string $token): array
    {
        $file = tempnam(sys_get_temp_dir(), 'idno-micropub-scope-');
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

        try {
            return $this->micropub($token, ['file' => new \CURLFile($file, 'image/png', 'picture.png')]);
        } finally {
            unlink($file);
        }
    }

    /**
     * Deletes the file that an upload response named in its Location header, if there is one.
     */
    private function deleteUploaded(array $upload): void
    {
        if (preg_match('#^Location: \S+/file/([0-9a-f]+)#mi', $upload['headers'], $match)) {
            $file = \Idno\Entities\File::getByID($match[1]);
            if ($file) {
                $file->delete();
            }
        }
    }

    /**
     * What the file store holds (the site's upload directory), by path. Nothing else writes to it while a test runs.
     *
     * @return list<string> The sorted paths of the files under the upload directory.
     */
    private function storedFiles(): array
    {
        $root = (string) Idno::site()->config()->uploadpath;
        $this->assertDirectoryExists($root, 'The upload directory must be there to count what is stored in it.');
        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $item) {
            $paths[] = $item->getPathname();
        }
        sort($paths);

        return $paths;
    }

    /**
     * A complete request to like a post, which the endpoint would store for a token that may publish.
     *
     * @return array<string, string> The form fields of the annotation request.
     */
    private function like(\IdnoPlugins\Status\Status $status): array
    {
        return [
            'h' => 'annotation',
            'type' => 'like',
            'url' => 'http://example.com/' . $status->getSlug(),
            'username' => 'A Reader',
            'userurl' => 'http://reader.example.com/',
            'userphoto' => 'http://reader.example.com/photo.jpg',
        ];
    }

    /**
     * A random string to put in a post's body so the test can tell whether that post was stored.
     *
     * @return string The marker.
     */
    private function marker(): string
    {
        return 'micropubscopemarker' . md5(rand() . microtime(true));
    }

    /**
     * The statuses owned by the test member, whoever may see them.
     *
     * @return array The statuses, or an empty array when there are none.
     */
    private function statuses(): array
    {
        Idno::site()->db()->setIgnoreAccess(true);
        $statuses = \IdnoPlugins\Status\Status::get(['owner' => static::$member->getID()], [], 100);
        Idno::site()->db()->setIgnoreAccess(false);

        return $statuses ?: [];
    }

    /**
     * Whether the test member has a status whose body contains the marker.
     *
     * @param string $marker The text to look for in the bodies.
     */
    private function statusExists(string $marker): bool
    {
        foreach ($this->statuses() as $status) {
            if (strpos((string) $status->body, $marker) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Saves a public status with a fresh marker as the test member, and deletes it when the test ends.
     *
     * @return \IdnoPlugins\Status\Status The saved status.
     */
    private function createStatus(): \IdnoPlugins\Status\Status
    {
        $old = $this->swapUser(static::$member);
        $status = new \IdnoPlugins\Status\Status();
        $status->body = $this->marker();
        $status->setAccess('PUBLIC');
        $this->assertNotEmpty($status->save(), 'The status should have been saved.');
        $this->toDelete[] = $status;
        $this->swapUser($old);

        return $status;
    }

    /**
     * Make a request over HTTP, with no cookies.
     *
     * @return array 'status', 'headers' and 'body'
     */
    private function request(string $method, string $path, array|string|null $body = null, array $headers = []): array
    {
        $curl = curl_init(Idno::site()->config()->getURL() . $path);
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_HEADER, true);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($curl, CURLOPT_TIMEOUT, 30);
        if ($body !== null) {
            $multipart = is_array($body) && array_filter($body, 'is_object');
            curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($body) && !$multipart ? http_build_query($body) : $body);
        }
        if ($headers) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
        }
        $response = (string) curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
        unset($curl);

        return ['status' => $status, 'headers' => substr($response, 0, $headerSize), 'body' => substr($response, $headerSize)];
    }
}
