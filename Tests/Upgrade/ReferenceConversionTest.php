<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Doctrine\DBAL\Connection;
use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Queue\LegacyQueueDrain;
use Idno\Queue\QueuedEvent;
use Idno\Storage\AttributeTypeMap;
use Idno\Storage\IndexedFields;
use Idno\Storage\Platform\MySqlDialect;
use Idno\Storage\SchemaCatalog;
use Idno\Storage\SchemaMigrator;
use Idno\Upgrade\LegacyDataCopier;
use Idno\Upgrade\References\UnresolvedReferences;
use Idno\Upgrade\References\UploadedFiles;
use Idno\Upgrade\SchemaState;
use Idno\Upgrade\UpgradeLock;
use Idno\Upgrade\UpgradeProgress;
use Idno\Upgrade\UpgradeRunner;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Tests\Storage\PrivateDatabase;
use Tests\Support\WebServer;
use Tests\Unit\Queue\CollectingLogger;

/**
 * What the upgrade from Idno 1.x does to the references between records: a record that named another by its public address now names it by its record id,
 * proven by what is STORED (the `owner` column, the documents, the settings, the files' metadata), not by what the site does with the old or the new form. On a
 * private database of the rig's MySQL or MariaDB server, with the site's files in a directory of the test's own (ReferenceWorld builds the 1.x site).
 *
 * The behaviour tests start the upgraded site on PHP's built-in web server, as UpgradeEndToEndTest does, and ask it as a member, as a visitor and as an owner.
 */
final class ReferenceConversionTest extends TestCase
{
    /** The size of the large site of the stepped upgrade: its posts, and how many of them attach a file. */
    private const CROWD = 1100;

    private const CROWD_FILES = 250;

    private ?LegacyFixture $fixture = null;

    private ?ReferenceWorld $world = null;

    private ?ReferenceWorld $other = null;

    private ?LegacyFixture $otherFixture = null;

    private string $directory = '';

    private string $uploads = '';

    private string $url = '';

    private string $dbname = '';

    private ?WebServer $server = null;

    /** @var array<string, mixed> settings the 1.x configuration holds besides the usual ones */
    private array $worldSettings = [];

    /** Makes a temporary directory with an uploads folder and picks a free port (never the rig's) for the site's address. */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-references-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
        $this->uploads = $this->directory . '/uploads/';
        mkdir($this->uploads, 0700);
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, strrpos($name, ':') + 1);
        self::assertNotSame(8089, $port);
        $this->url = 'http://127.0.0.1:' . $port . '/';
    }

    /** Stops the web server, drops the private databases and deletes the temporary directory. */
    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
        $this->fixture?->drop();
        $this->otherFixture?->drop();
        $this->fixture = $this->otherFixture = null;
        $this->world = $this->other = null;
        if ($this->directory !== '' && is_dir($this->directory)) {
            WebServer::removeTree($this->directory);
        }
    }

    // ------------------------------------------------------------------ the cases

    // Catches: a member of a group losing the group's posts, or the group's own member losing the right to edit them, after the upgrade rewrote the references.
    public function testAGroupPostKeepsItsReadersAndItsOwnerAfterTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();
        $db = $this->db();

        // Stored: the post's owner and audience are ids, the group's lists hold ids
        $post = $this->document('group-post');
        $this->assertSame($world->ids['dana'], $post['owner']);
        $this->assertSame($world->ids['dana'], $db->fetchOne('select owner from idno_entities where id = ?', [$world->ids['group-post']]), 'the owner column');
        $this->assertSame($world->ids['team'], $post['access']);
        $group = $this->document('team');
        $this->assertSame([$world->ids['dana'], $world->ids['bob']], $group['read']);
        $this->assertSame([$world->ids['dana']], $group['admin']);

        // Behaviour: the owner edits, the member reads, a visitor does not
        $this->startServer();
        $dana = $this->logIn('dana');
        $bob = $this->logIn('bob');
        $view = '/view/' . $world->ids['group-post'];
        $this->assertSame(200, $this->get($view, $bob)['status'], 'a member of the group reads the post');
        $this->assertStringContainsString('A post for the team.', $this->get($view, $bob)['body']);
        $edit = $this->get('/status/edit/' . $world->ids['group-post'], $dana);
        $this->assertSame(200, $edit['status'], 'the owner opens the edit form: ' . substr(strip_tags($edit['body']), 0, 600) . $this->log());
        $this->assertNotSame(200, $this->get('/status/edit/' . $world->ids['group-post'], $bob)['status'], 'a member of the group who does not own it does not');
        $visitor = $this->get($view);
        $this->assertNotSame(200, $visitor['status'], 'a visitor does not read it');
        $this->assertStringNotContainsString('A post for the team.', $visitor['body']);
    }

    // Catches: the file of a members-only post served to a visitor once its post was named by id (the file named it by public id), and a file of a public post lost.
    public function testAPhotoOfAMembersOnlyPostIsClosedToVisitorsAfterTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();

        // Stored: the files name their post by id beside the old key (which is kept, for the way back to 1.x); the old file now names its photo
        $public = $world->files()->find($world->ids['file-public']);
        $this->assertNotNull($public);
        $this->assertSame($world->ids['public-file-post'], $public->metadata['attached_entity_id'] ?? null);
        $this->assertSame($world->uuid('public-file-post'), $public->metadata['attached_entity'] ?? null, 'the old key is kept');
        $this->assertSame($world->ids['members-file-post'], $world->files()->find($world->ids['file-members'])?->metadata['attached_entity_id'] ?? null);
        $this->assertSame($world->ids['photo'], $world->files()->find($world->ids['file-old'])?->metadata['attached_entity_id'] ?? null, 'a file that named no post is given the one that attaches it');
        $this->assertArrayNotHasKey('attached_entity', $world->files()->find($world->ids['file-old'])?->metadata ?? [], 'and no old key is invented');
        $this->assertSame($world->ids['photo'], $world->files()->find($world->ids['file-thumb'])?->metadata['attached_entity_id'] ?? null, 'a thumbnail too');
        $this->assertSame($world->folder(), $this->db()->fetchOne("select json_unquote(`value`) from idno_settings where name = 'file_path_host'"), 'the folder the files were found in is kept');

        // Behaviour: a visitor is given the public post's file and none of the members-only post's; a member is given both
        $this->startServer();
        $bob = $this->logIn('bob');
        $file = $this->get('/file/' . $world->ids['file-public'] . '/a.png');
        $this->assertSame(200, $file['status'], substr($file['body'], 0, 600) . $this->log());
        $this->assertSame(404, $this->get('/file/' . $world->ids['file-members'] . '/b.png')['status'], 'a visitor is told the file is not there');
        $this->assertSame(200, $this->get('/file/' . $world->ids['file-members'] . '/b.png', $bob)['status'], 'a member is given it');
    }

    // Catches: the follows of a member, a closed account's posts, or a pending ActivityPub delivery lost or made readable by the rewrite.
    public function testFollowsClosedAccountsAndPendingEventsSurviveTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();
        $db = $this->db();

        // The follows: re-keyed by id in the shape they had; the follow of nobody is kept under its public id
        $alice = $this->document('alice');
        $this->assertSame([$world->ids['bob'], $world->url . 'view/' . $this->idOf('gone')], array_keys($alice['following']));
        $this->assertSame(['name' => 'Bob'], $alice['following'][$world->ids['bob']]);
        $this->assertSame([$world->ids['bob'], $world->ids['carol']], $this->document('dana')['following'], 'the 2014 shape holds ids as values');
        $this->assertArrayNotHasKey('pubsub_pending', $this->document('dana'), 'a wait for a hub that expired in a day is not carried over');

        // The closed set: ids are written (the public ids stay, for what closes and opens an account)
        $closed = json_decode((string) $db->fetchOne("select `value` from idno_settings where name = 'closed_account_ids'"), true);
        $this->assertEqualsCanonicalizing([$world->ids['carol'], $world->ids['erin'], $world->ids['frank']], $closed);

        // The other kinds
        $this->assertSame($world->ids['dana'], $this->document('follower')['user_id']);
        $this->assertArrayNotHasKey('user_uuid', $this->document('follower'));
        $this->assertSame($world->ids['bob'], $this->document('token')['user_id']);
        $this->assertSame($world->ids['public-file-post'], $this->document('like')['object_context_id']);
        $this->assertSame($world->ids['alice'], $this->document('invitation')['invited_by']);
        $this->assertSame($world->ids['carol'], $this->document('handle')['account_id']);

        // Behaviour: the closed account's post is still hidden from a visitor and from a member
        $this->startServer();
        $this->assertNotSame(200, $this->get('/view/' . $world->ids['closed-post'])['status']);
        $this->assertNotSame(200, $this->get('/view/' . $world->ids['closed-post'], $this->logIn('bob'))['status']);
        $this->assertSame(200, $this->get('/view/' . $world->ids['public-file-post'])['status'], 'and an open account\'s post is not');

        // The event of the previous queue runs as the member and names them by id, and is moved once
        $store = PrivateDatabase::recordStore($this->db(), null, new AttributeTypeMap());
        $bus = $this->bus();
        $logger = new CollectingLogger();
        $drain = new LegacyQueueDrain($this->db(), $store, $bus, $logger);
        $this->assertSame(['moved' => 2, 'left' => 0], $drain->drain());
        $this->assertCount(2, $bus->sent);
        $events = [];
        foreach ($bus->sent as $sent) {
            $events[$sent->event] = $sent;
        }
        $this->assertSame($world->ids['dana'], $events['activitypub/deliver']->runAs);
        $this->assertSame($world->ids['dana'], $events['activitypub/deliver']->data['user_id']);
        $this->assertArrayNotHasKey('user_uuid', $events['activitypub/deliver']->data);
        $this->assertSame($world->ids['carol'], $events['account/remove']->data['account_id'], 'the deletion that was running carries on for the same account');
        $this->assertSame(['moved' => 0, 'left' => 0], $drain->drain(), 'a second drain delivers nothing again');
    }

    // Catches: a member whose deletion was still running on Idno 1.9 coming back to life after the upgrade: their posts readable by visitors and by other members again.
    public function testPostsOfAMemberWhoseDeletionWasStillRunningAreHiddenFromVisitorsAndOtherMembersAfterTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();
        $db = $this->db();

        // Stored: every account closed on 1.9 is in the set by id, with its public id beside it; the marks are as 1.9 left them
        $this->assertEqualsCanonicalizing([$world->ids['carol'], $world->ids['erin'], $world->ids['frank']], json_decode((string) $db->fetchOne("select `value` from idno_settings where name = 'closed_account_ids'"), true), 'closed by the job that was running, closed with no mark, marked with no closing time');
        $this->assertEqualsCanonicalizing([$world->uuid('carol'), $world->uuid('erin'), $world->uuid('frank')], json_decode((string) $db->fetchOne("select `value` from idno_settings where name = 'closed_accounts'"), true));
        $this->assertSame($world->url . 'accounts', $this->document('mark-carol')['owner'], 'a mark is left as it was');
        $this->assertSame($world->uuid('carol'), $this->document('mark-carol')['account_uuid']);
        $this->assertSame($world->url . 'view/' . $this->idOf('deleted-account'), $this->document('mark-gone')['account_uuid']);
        $listed = $db->fetchAllAssociative('select record_id, field, value from ' . UnresolvedReferences::TABLE . ' where record_id in (?, ?, ?, ?)', [$world->ids['mark-carol'], $world->ids['mark-frank'], $world->ids['mark-gone'], $world->ids['handle']]);
        $this->assertSame([['record_id' => $world->ids['mark-gone'], 'field' => 'account_uuid', 'value' => $world->url . 'view/' . $this->idOf('deleted-account')]], $listed, 'a mark of no member is listed, and nothing else about the marks and the reserved handle is');

        // Behaviour: a visitor and another member are told the posts are not there; the administrator still reads them; an open account's post is read by all
        $this->startServer();
        $bob = $this->logIn('bob');
        $alice = $this->logIn('alice');
        foreach (['closed-post' => 'A post of an account that was closed.', 'closed-unmarked-post' => 'A post of an account that was closed with no mark.', 'closed-unflagged-post' => 'A post of an account whose mark was made before its closing time was.'] as $name => $text) {
            $view = '/view/' . $world->ids[$name];
            $this->assertNotSame(200, $this->get($view)['status'], $name . ' is hidden from a visitor');
            $visitor = $this->get($view);
            $this->assertStringNotContainsString($text, $visitor['body']);
            $this->assertNotSame(200, $this->get($view, $bob)['status'], $name . ' is hidden from another member');
            $this->assertStringNotContainsString($text, $this->get($view, $bob)['body']);
            $this->assertSame(200, $this->get($view, $alice)['status'], $name . ' is still read by an administrator: ' . $this->log());
        }
        $home = $this->get('/', $bob)['body'];
        $this->assertStringNotContainsString('A post of an account that was closed.', $home, 'and it is in no listing');
        $this->assertSame(200, $this->get('/view/' . $world->ids['public-file-post'])['status'], 'a post of an open account is read as before');
    }

    // Catches: a WebSub subscription made on Idno 1.9 with a secret taking an unsigned delivery after the upgrade, because the secret was kept under the followed
    // member's public id and is looked up by id.
    public function testASubscriptionMadeOnRelease19WithASecretStillIgnoresUnsignedDeliveriesAfterTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();

        // Stored: the secret is under Bob's id, the one of a member who is gone is where it was, and nothing about a secret is listed
        $secrets = $this->document('dana')['pubsub_secrets'];
        $this->assertSame([$world->ids['bob'] => ReferenceWorld::SECRET, $world->url . 'view/' . $this->idOf('gone') => 'the-secret-of-a-member-who-is-gone'], $secrets);
        foreach ($this->db()->fetchAllAssociative('select value from ' . UnresolvedReferences::TABLE . " where field = 'pubsub_secrets'") as $row) {
            $this->assertSame($world->url . 'view/' . $this->idOf('gone'), $row['value']);
        }

        // Behaviour: the hub's signed delivery is handed on and an unsigned one is not
        $events = $this->directory . '/websub-events.json';
        file_put_contents($events, '');
        $this->startServer();
        $address = '/pubsub/callback/' . $world->ids['dana'] . '/' . $world->ids['bob'];
        $body = '<feed xmlns="http://www.w3.org/2005/Atom"><title>Bob</title></feed>';
        $unsigned = $this->send('POST', $address, ['Content-Type: application/atom+xml'], $body);
        $this->assertSame(200, $unsigned['status'], 'the hub is not told: ' . $this->log());
        $this->assertSame('', trim((string) file_get_contents($events)), 'an unsigned delivery is not handed on');
        $signed = $this->send('POST', $address, ['Content-Type: application/atom+xml', 'X-Hub-Signature: sha256=' . hash_hmac('sha256', $body, ReferenceWorld::SECRET)], $body);
        $this->assertSame(200, $signed['status']);
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($events))));
        $this->assertCount(1, $lines, 'the delivery signed with the secret is handed on once');
        $this->assertSame(['event' => 'websub/received', 'subscriber' => 'dana', 'subscription' => 'bob'], array_intersect_key(json_decode($lines[0], true), array_flip(['event', 'subscriber', 'subscription'])));
    }

    // Catches: the ban of a member no longer naming the administrator who made it, or the ban itself being lost by the upgrade.
    public function testTheBanOfAMemberIsKeptAndNamesItsAdministratorById(): void
    {
        $world = $this->world();
        $this->upgrade();

        $this->assertSame($world->ids['alice'], $this->document('gina')['banned_by'], 'the administrator who banned the member');
        $this->assertSame(1_700_000_600, $this->document('gina')['banned'], 'and the ban is as it was');
    }

    // Catches: an upgraded portfolio listing nothing (it named its posts by public id; the plugin finds them by record id), or losing the order of its posts.
    public function testAPortfolioNamesItsPostsByIdInTheirOrderAfterTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();

        $portfolio = $this->document('portfolio');
        $this->assertSame($world->ids['alice'], $portfolio['owner']);
        $this->assertSame([$world->ids['public-file-post'], $world->ids['group-post']], $portfolio['items']);
        $this->assertSame([], $this->db()->fetchAllAssociative('select record_id, field from ' . UnresolvedReferences::TABLE . ' where record_id = ?', [$world->ids['portfolio']]), 'it is not listed');
    }

    // Catches: a moderation case of a 1.9 site no longer naming its post, the member it is about, the administrator who resolved it or who wrote a note after
    // the upgrade (the queue shows an empty case), a report of the same post no longer joining the case it was made for (the key is made from the post), or
    // the reporters being mailed once more for a review they were told of (their keys are made from the reporter).
    public function testAModerationCaseKeepsWhatItNamesAfterTheUpgrade(): void
    {
        $world = $this->world();
        $this->upgrade();

        $case = $this->document('case');
        $this->assertSame($world->ids['public-file-post'], $case['target_uuid'], 'the post');
        $this->assertSame($world->ids['bob'], $case['subject_uuid'], 'the member it is about');
        $this->assertSame($world->ids['alice'], $case['resolved_by'], 'who resolved it');
        $this->assertSame($world->ids['alice'], $case['notes'][0]['by'], 'who wrote the note');
        $this->assertSame(['Nothing to do.', 'Alice', 1_700_000_700], [$case['notes'][0]['text'], $case['notes'][0]['by_name'], $case['notes'][0]['time']], 'the rest of the note is as it was');
        $this->assertSame(sha1("post\n" . $world->ids['public-file-post'] . "\n"), $case['target_key'], 'the key a new report of the post is looked up by');
        $this->assertSame([sha1($world->ids['dana']) => 'none'], $case['reviewed_mailed'], 'the reporter told is named by id');
        $this->assertSame([$world->url . 'moderation', 'MODERATION'], [$case['owner'], $case['access']], 'a record of the site itself: owner and audience are no references');

        $member = $this->document('case-member');
        $this->assertSame([$world->ids['bob'], $world->ids['bob']], [$member['target_uuid'], $member['subject_uuid']]);
        $this->assertSame(sha1("profile\n" . $world->ids['bob'] . "\n"), $member['target_key']);
        $this->assertSame([$world->ids['alice'], $world->url . 'view/' . $this->idOf('nobody')], [$member['notes'][0]['by'], $member['notes'][1]['by']], 'a note of an administrator who is gone is left as it was');

        $this->assertSame($world->ids['dana'], $this->document('report')['reporter_uuid']);
        $this->assertSame($world->ids['case'], $this->document('report')['case_id'], 'the report still belongs to its case');
        $log = $this->document('log');
        $this->assertSame([$world->ids['alice'], $world->ids['bob']], [$log['actor_uuid'], $log['subject_uuid']]);
        $this->assertSame([], $this->db()->fetchAllAssociative('select record_id, field from ' . UnresolvedReferences::TABLE . ' where record_id in (?, ?, ?, ?)', [$world->ids['case'], $world->ids['case-member'], $world->ids['report'], $world->ids['log']]), 'a note of a deleted administrator is no failure');
    }

    // Catches: an upgraded site's open case about a comment no longer finding its comment (it was kept under the comment's address, and a comment is found by its
    // id), the removed comment's author being lost, and the case about the comment no longer matching a new report of it.
    public function testAModerationCaseAboutACommentStillNamesTheComment(): void
    {
        $world = $this->world();
        $this->upgrade();

        $id = md5('bobs comment');
        $case = $this->document('case-comment');
        $this->assertSame($world->ids['annotated-post'], $case['target_uuid']);
        $this->assertSame($id, $case['target_local'], 'the comment is named by its id');
        $this->assertSame(sha1("comment\n" . $world->ids['annotated-post'] . "\n" . $id), $case['target_key']);
        $this->assertSame($world->commentAddress(), $case['kept_comment']['local'], 'the key the comment was stored under stays');
        $this->assertSame($world->ids['bob'], $case['kept_comment']['annotation']['owner_id'], 'the removed comment names its author by id');
        $this->assertArrayNotHasKey('owner_url', $case['kept_comment']['annotation']);
        $this->assertSame([sha1($world->ids['dana']) => 'action', sha1($world->ids['carol']) => 'none', sha1($world->url . 'view/' . $this->idOf('nobody')) => 'none'], $case['reviewed_mailed'], 'a reporter who is gone keeps the key it had');
        $this->assertSame($world->commentAddress(), $case['snapshot']['url'], 'what was shown when it was reported is kept as it was');
    }

    // Catches: a reference to no record rewritten, dropped or guessed (a wrong member given a post), or the administrator never told which ones were left.
    public function testAReferenceToNoRecordIsListedForTheAdministrator(): void
    {
        $world = $this->world();
        $this->upgrade();
        $db = $this->db();

        // Exactly the references that match no record byte for byte are left and listed: another record's, another spelling's, another scheme's
        $listed = $db->fetchAllAssociative('select collection, record_id, field, value from ' . UnresolvedReferences::TABLE . ' order by record_id, field');
        $expected = [
            ['alice', 'following', $world->url . 'view/' . $this->idOf('gone')],
            ['orphan-post', 'owner', $this->document('orphan-post')['owner']],
            ['case-post', 'owner', strtoupper($world->uuid('bob'))],
            ['scheme-post', 'access', $this->document('scheme-post')['access']],
            ['control-post', 'access', "https://elsewhere.example/view/x\nINJECTED"],
            ['dana', 'following', null],
            ['dana', 'pubsub_secrets', $world->url . 'view/' . $this->idOf('gone')],
            ['mark-gone', 'account_uuid', $world->url . 'view/' . $this->idOf('deleted-account')],
        ];
        $found = [];
        foreach ($listed as $row) {
            $this->assertSame('entities', $row['collection']);
            $found[$row['record_id'] . ' ' . $row['field']] = $row['value'];
        }
        foreach ($expected as [$name, $field, $value]) {
            if ($value === null) {
                continue;
            }
            $this->assertSame($value, $found[$world->ids[$name] . ' ' . $field] ?? null, $name . ' ' . $field);
        }
        $this->assertCount(7, $listed, 'nothing else is listed: ' . json_encode($listed));
        // ...and each is left exactly as it was
        $this->assertSame(strtoupper($world->uuid('bob')), $this->document('case-post')['owner'], 'a value that differs only in case is not matched');
        $this->assertSame($this->document('orphan-post')['owner'], $world->url . 'view/' . $this->idOf('nobody') . '<b>x</b>');
        $this->assertSame($found[$world->ids['scheme-post'] . ' access'], $this->document('scheme-post')['access'], 'a value that differs only in scheme is not matched');

        // The administrator sees the count and the first of them, escaped, on the legacy tables page, and a person at the console sees them without a line break
        $this->startServer();
        $page = $this->get('/admin/legacytables/', $this->logIn('alice'));
        $this->assertSame(200, $page['status'], substr($page['body'], 0, 1500));
        $this->assertStringContainsString('id="legacytables-unresolved"', $page['body']);
        $this->assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $page['body']);
        $this->assertStringNotContainsString('<b>x</b>', $page['body']);
        $this->server?->stop();
        $this->server = null;
        [$code, $out] = $this->console('idno:upgrade');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('7 references', $out);
        $this->assertDoesNotMatchRegularExpression('/^INJECTED/m', $out, 'a line break inside a value does not start a line of its own');
    }

    // Catches: an upgrade stopped between two batches of the conversion ending with different data than one that was not (a record converted twice, or not at all).
    public function testAnUpgradeStoppedDuringConversionEndsWithTheSameData(): void
    {
        $this->world();
        $this->upgrade();
        $whole = $this->dump($this->world());

        $this->other = $this->otherWorld();
        $connection = $this->otherFixture->connection;
        // Copy, rename and verify; then convert one batch at a time, each by a copier that has never seen the one before
        $this->prepare($connection);
        $steps = 0;
        do {
            $copier = $this->copier($connection);
            $progress = $copier->step(0.0);
            ++$steps;
            $this->assertLessThan(200, $steps);
        } while (!$progress->complete && $progress->error === null);
        $this->assertNull($progress->error);
        $this->assertGreaterThan(5, $steps, 'one unit of work a step: the conversion took several');
        $this->assertSame($whole, $this->dump($this->other, $connection));
    }

    // Catches: an upgrade stopped between two batches of a collection (the keyset resume, the state of the files carried in the cursor, the stop at a hundred files)
    // ending with other data than one that was not stopped, in the records or in the files' own metadata.
    public function testAnUpgradeStoppedAfterEveryBatchOfALargeSiteEndsWithTheSameData(): void
    {
        $written = $this->world()->addCrowd(self::CROWD, self::CROWD_FILES);
        $this->upgrade();
        $whole = $this->dump($this->world(), null, $written);
        $this->assertNotEmpty(array_filter($whole['files'], static fn (mixed $metadata): bool => is_array($metadata) && isset($metadata['attached_entity_id'])), 'the files were marked');

        $this->other = $this->otherWorld();
        $this->other->addCrowd(self::CROWD, self::CROWD_FILES);
        $connection = $this->otherFixture->connection;
        $this->prepare($connection);
        $steps = 0;
        $cursors = [];
        do {
            $copier = $this->copier($connection);
            $progress = $copier->step(0.0);
            ++$steps;
            $cursors[(string) ($progress->cursors['entities']['convert_cursor'] ?? '')] = true;
            $this->assertLessThan(2000, $steps);
        } while (!$progress->complete && $progress->error === null);
        $this->assertNull($progress->error);
        $middle = array_filter(array_keys($cursors), static fn (string $cursor): bool => str_contains($cursor, '>'));
        $this->assertGreaterThanOrEqual(3, count($middle), 'the conversion of the entities was stopped inside the collection, several times: ' . implode(' ', array_map(static fn (string $cursor): string => substr($cursor, 0, 3), array_keys($cursors))));
        $this->assertSame($whole, $this->dump($this->other, $connection, $written));
    }

    // Catches: a second run rewriting every record again (a write on every record each time the upgrade is run), or changing the data.
    // Catches: an upgraded member's comments no longer recognised as theirs (cannot edit or delete them), or a remote page's claim of a member's address made theirs.
    public function testAMembersOwnCommentIsStoredWithTheirIdAndARemoteOneIsNot(): void
    {
        $world = $this->world();
        $this->upgrade();

        $replies = $this->document('annotated-post')['annotations']['reply'];
        $own = array_values(array_filter($replies, static fn (array $reply): bool => ($reply['content'] ?? '') === 'Bob wrote this'))[0];
        $this->assertSame($world->ids['bob'], $own['owner_id'], 'the member the comment names');
        $this->assertArrayNotHasKey('owner_url', $own);
        $this->assertArrayNotHasKey('owner_image', $own);
        $this->assertSame('Bob', $own['owner_name']);
        $remote = array_values(array_filter($replies, static fn (array $reply): bool => ($reply['content'] ?? '') === 'A page that names Bob'))[0];
        $this->assertArrayNotHasKey('owner_id', $remote, 'a page that names the profile of a member is not that member');
        $this->assertSame($world->url . 'profile/bob', $remote['owner_url']);
    }

    public function testASecondRunWritesNothing(): void
    {
        $this->world();
        $copier = $this->upgrade();
        $this->assertGreaterThan(0, $copier->conversionTally()->writes(), 'the first run converts');
        $before = $this->dump($this->world());

        $this->db()->executeStatement('update idno_upgrade_progress set completed_at = null, convert_cursor = ?', ['']);
        $again = $this->copier($this->db());
        do {
            $progress = $again->step(60.0);
        } while (!$progress->complete && $progress->error === null);
        $this->assertNull($progress->error);
        $this->assertSame(0, $again->conversionTally()->writes(), 'nothing was written: ' . json_encode($again->conversionTally()));
        $this->assertSame($before, $this->dump($this->world()));
        $this->assertSame(7, (int) $this->db()->fetchOne('select count(*) from ' . UnresolvedReferences::TABLE), 'and nothing is listed twice');
    }

    // Catches: files of a site marked from the wrong folder (or from none), a site that found none of its files going on as if it had, or its data being changed anyway.
    public function testAnUploadsFolderThatHoldsNoneOfTheFilesStopsTheConversionAndChangesNothing(): void
    {
        $world = $this->world();
        $this->fixture?->prepareNewSchema();
        // The files are not where the site's address says (a site that was moved from another host)
        rename($this->uploads . $world->folder(), $this->uploads . 'elsewhere');
        $copier = $this->copier($this->db());
        for ($i = 0; $i < 400; ++$i) {
            $progress = $copier->step(60.0);
            if ($progress->complete || $progress->error !== null) {
                break;
            }
        }
        $this->assertFalse($progress->complete);
        $this->assertStringContainsString('file_path_host', (string) $progress->error);
        $moved = new \Idno\Storage\Files\FileStore(\Idno\Storage\Files\FilesystemFactory::fromConfig(['uploadpath' => $this->uploads]), 'elsewhere');
        $this->assertNotNull($moved->find($world->ids['file-public']));
        $this->assertArrayNotHasKey('attached_entity_id', $moved->find($world->ids['file-public'])->metadata, 'no file was marked');
        $this->assertFalse($this->db()->fetchOne("select 1 from idno_settings where name = 'file_path_host'"), 'no folder is guessed');
        $this->assertSame([], $this->db()->fetchFirstColumn('select collection from idno_upgrade_progress where convert_cursor is not null'), 'the wrong folder is found before the first record is converted');
    }

    // Catches: a site that truly has no local files being unable to upgrade at all, one that goes on without saying how many files it left, or one whose files can never be converted once they are back.
    public function testASiteWithoutItsFilesGoesOnAndConvertsThemWhenTheyAreThere(): void
    {
        $world = $this->world();
        $this->fixture?->prepareNewSchema();
        rename($this->uploads . $world->folder(), $this->uploads . 'elsewhere');
        $copier = $this->copier($this->db());
        $copier->withoutFiles();
        for ($i = 0; $i < 400; ++$i) {
            $progress = $copier->step(60.0);
            if ($progress->complete || $progress->error !== null) {
                break;
            }
        }
        $this->assertNull($progress->error);
        $this->assertTrue($progress->complete);
        $this->assertSame($world->ids['dana'], $this->document('group-post')['owner'], 'the records were converted');
        $left = $copier->unconvertedFiles();
        $this->assertSame(4, $left, 'the files that were not in the folder are counted');
        $this->assertSame($left, (int) json_decode((string) $this->db()->fetchOne("select value from idno_settings where name = 'files_not_converted'")), 'and the count is stored');

        // The files come back: converting them again marks them, and what is left is none
        rename($this->uploads . 'elsewhere', $this->uploads . $world->folder());
        $later = $this->copier($this->db());
        $result = $later->convertFiles();
        $this->assertNotNull($result);
        $this->assertTrue($result['found']);
        $this->assertSame(0, $result['missing']);
        $this->assertGreaterThan(0, $result['marked']);
        $store = new \Idno\Storage\Files\FileStore(\Idno\Storage\Files\FilesystemFactory::fromConfig(['uploadpath' => $this->uploads]), $world->folder());
        $this->assertSame($world->ids['public-file-post'], $store->find($world->ids['file-public'])->metadata['attached_entity_id']);
        $this->assertSame(0, $later->unconvertedFiles());
        $again = $this->copier($this->db())->convertFiles();
        $this->assertSame(0, $again['marked'], 'a repeated run marks nothing');
    }

    // Catches: `--without-files` leaving unmarked the files that ARE in the folder (a members-only post's picture would be served to anyone with its address), or not counting the one that is not.
    public function testGoingOnWithoutFilesStillMarksTheFilesThatArePresentAndCountsTheMissingOne(): void
    {
        $world = $this->world();
        $this->fixture?->prepareNewSchema();
        $world->files()->delete($world->ids['file-old']);
        $copier = $this->copier($this->db());
        $copier->withoutFiles();
        for ($i = 0; $i < 400; ++$i) {
            $progress = $copier->step(60.0);
            if ($progress->complete || $progress->error !== null) {
                break;
            }
        }
        $this->assertNull($progress->error);
        $this->assertTrue($progress->complete);
        $files = $world->files();
        $this->assertSame($world->ids['members-file-post'], $files->find($world->ids['file-members'])->metadata['attached_entity_id'], 'a file that is there is marked with its post');
        $this->assertSame($world->ids['public-file-post'], $files->find($world->ids['file-public'])->metadata['attached_entity_id']);
        $this->assertSame(1, $copier->unconvertedFiles(), 'the file that is not there is counted');
    }

    // Catches: a stored reference that the conversion forgot (one that is in no list of fields): it would stop working when records are known by id only.
    public function testNoStoredDocumentHoldsThePublicIdOfARecordUnlessItIsOnPurpose(): void
    {
        $world = $this->world();
        $this->upgrade();
        $db = $this->db();
        $public = array_flip($db->fetchFirstColumn('select uuid from idno_entities'));
        $this->assertNotEmpty($public);
        // Addresses on purpose: the record's own, the setting kept beside its ids, and a queued event's member (moved when the queue is drained)
        $onPurpose = ['uuid' => 'the record\'s own public id', 'closed_accounts' => 'kept beside closed_account_ids', 'runAsContext' => 'a queued event: moved when the queue is drained'];
        // The fields of the classes this code does not have yet (docs/agents/upgrade.md lists them): the upgrade leaves them as they are for the day each plugin arrives
        $notHereYet = [
            'Idno\\Entities\\ClosedAccount' => ['account_uuid'],
            'IdnoPlugins\\Moderation\\Entities\\ModerationCase' => ['target_uuid', 'subject_uuid', 'resolved_by', 'notes'],
        ];
        $walk = function (mixed $value, string $where) use (&$walk, $public, $world): void {
            if (is_string($value)) {
                $this->assertArrayNotHasKey($value, $public, $where . ' holds the public id of a record (' . $world->swapAdministrator($value) . ')');
            } elseif (is_array($value)) {
                foreach ($value as $key => $each) {
                    if (is_string($key)) {
                        $this->assertArrayNotHasKey($key, $public, $where . ' has the public id of a record as a key');
                    }
                    $walk($each, $where . '.' . $key);
                }
            }
        };
        $checked = 0;
        foreach (['entities', 'reader', 'site'] as $collection) {
            foreach ($db->fetchAllAssociative('select id, data from idno_' . $collection) as $row) {
                $document = json_decode((string) $row['data'], true);
                foreach ($document as $field => $value) {
                    if (!isset($onPurpose[$field]) && !in_array($field, $notHereYet[$document['entity_subtype'] ?? ''] ?? [], true)) {
                        $walk($value, $collection . ' ' . $row['id'] . ' ' . $field);
                    }
                }
                ++$checked;
            }
        }
        foreach ($db->fetchAllKeyValue('select name, `value` from idno_settings') as $name => $value) {
            if (!isset($onPurpose[$name])) {
                $walk(json_decode((string) $value, true), 'the setting ' . $name);
            }
        }
        $this->assertGreaterThan(20, $checked);
    }

    // Catches: a convert cursor that does not fit its column once the batch ends at the longest record id: the upgrade would fail on every retry.
    public function testTheConvertCursorHoldsTheLongestRecordIdWithItsPrefix(): void
    {
        $this->world();
        $this->fixture?->prepareNewSchema();
        $cursor = 'f>' . str_repeat('x', 255);
        $this->db()->executeStatement("insert into idno_upgrade_progress (collection, source_rows, source_existed, copied, rejected, convert_cursor) values ('entities', 0, 0, 0, 0, ?)", [$cursor]);
        $this->assertSame($cursor, $this->db()->fetchOne("select convert_cursor from idno_upgrade_progress where collection = 'entities'"));
    }

    // Catches: the way through the wrong-folder stop being unreachable (or not said) at the console, and --convert-files not marking the files once they are back.
    public function testTheConsoleStopsOnAWrongFolderGoesOnWithoutFilesAndConvertsThemLater(): void
    {
        $world = $this->world();
        rename($this->uploads . $world->folder(), $this->uploads . 'elsewhere');
        [$code, , $err] = $this->console('idno:upgrade');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--without-files', $err);
        [$code, $out] = $this->console('idno:upgrade', '--without-files');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/\d+ files? that posts attach (was|were) not in the upload folder and (was|were) not converted/', $out);
        rename($this->uploads . 'elsewhere', $this->uploads . $world->folder());
        [$code, $out] = $this->console('idno:upgrade', '--convert-files');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('were marked with their posts; 0 were not in the upload folder', $out);
        $this->assertStringNotContainsString('not converted', $out);
    }

    // Catches: a stored reference left as a public address, which the site would keep reading through the bridge for ever.
    public function testNoStoredReferenceIsLeftAsAPublicAddressUnlessItIsListed(): void
    {
        $world = $this->world();
        $this->upgrade();
        $db = $this->db();
        $listed = [];
        foreach ($db->fetchAllAssociative('select record_id, field from ' . UnresolvedReferences::TABLE) as $row) {
            $listed[$row['record_id'] . ' ' . $row['field']] = true;
        }
        $fields = ['owner', 'access', 'read', 'write', 'admin', 'following', 'invited_by', 'object_context_uuid', 'user_uuid', 'account_uuid'];
        $local = $world->url . 'view/';
        $checked = 0;
        foreach ($db->fetchAllAssociative('select id, owner, data from idno_entities') as $row) {
            $this->assertFalse(str_starts_with((string) $row['owner'], $local) && !isset($listed[$row['id'] . ' owner']), 'the owner column of ' . $row['id']);
            $document = json_decode((string) $row['data'], true);
            foreach ($fields as $field) {
                if (!array_key_exists($field, $document) || ($field === 'account_uuid' && ($document['entity_subtype'] ?? '') === 'Idno\\Entities\\ClosedAccount')) {
                    // (1.9's mark of a closed account is left as it was: its account is in the stored set of closed accounts)
                    continue;
                }
                $values = is_array($document[$field]) ? array_merge(array_keys($document[$field]), array_values(array_filter($document[$field], 'is_string'))) : [$document[$field]];
                foreach ($values as $value) {
                    if (is_string($value) && str_starts_with($value, $local) && !isset($listed[$row['id'] . ' ' . $field])) {
                        $this->fail($field . ' of ' . $row['id'] . ' still holds a public address: ' . $value);
                    }
                    ++$checked;
                }
            }
        }
        $this->assertGreaterThan(20, $checked);
    }

    // Catches: a site whose files are in a bucket being told its files are not in the folder, or having them copied or moved, or its access key and secret
    // (saved in the database by 1.x) surviving the upgrade; and the line that tells the upgrader about the credentials being missing, repeated or untrue
    public function testA1xSiteWithItsFilesInABucketUpgradesWithItsFilesInPlace(): void
    {
        $this->worldSettings = ['aws_key' => 'AKIAEXAMPLEKEY', 'aws_secret' => 'wJalrEXAMPLESECRET', 'aws_region' => 'us-east-1'];
        $world = $this->world();
        // A superseded configuration row that holds the old credentials too: the upgrade keeps it in its rejects
        $this->fixture?->insert('config', ['title' => 'Older', 'url' => $this->url, 'created' => 1_600_000_000] + $this->worldSettings);
        $this->fixture?->prepareNewSchema();
        $bucket = $this->bucketOfTheFiles();
        $before = array_keys($bucket->objects);
        $configBefore = $this->checksum('config');

        $reports = $this->stepToTheEnd($this->bucketCopier($bucket), $progress);

        $this->assertNull($progress->error);
        $this->assertTrue($progress->complete);
        $this->assertSame($world->ids['public-file-post'], json_decode($bucket->objects['up/' . $world->folder() . '/' . $this->keyOf($world->ids['file-public']) . '.data'], true)['attached_entity_id'], 'the file is marked where it is');
        $this->assertSame($before, array_keys($bucket->objects), 'no object was copied, moved or removed');
        foreach ($bucket->requests as $request) {
            $this->assertFalse($request['method'] === 'PUT' && str_ends_with($request['key'], '.file'), 'the bytes of a file are never written');
            $this->assertFalse($request['method'] === 'DELETE' && !str_contains($request['key'], '.idno-files-check-'), 'the only object deleted is the check\'s own');
        }
        $this->assertSame($configBefore, $this->checksum('legacy_config'), 'the 1.x configuration table is untouched');
        $this->assertSame([], $this->db()->fetchFirstColumn("select name from idno_settings where name in ('aws_key', 'aws_secret')"), 'the stored key and secret are removed');
        $this->assertSame([], array_filter($this->db()->fetchFirstColumn('select contents from ' . \Idno\Upgrade\RowWriter::REJECTS . " where collection = 'config'"), static fn (string $contents): bool => str_contains($contents, 'AKIAEXAMPLEKEY') || str_contains($contents, 'wJalrEXAMPLESECRET')), 'nor does a copy of an older configuration keep them');
        $lines = array_values(array_filter($reports, static fn (string $line): bool => str_contains($line, 'access key and secret')));
        $this->assertCount(1, $lines, 'said once');
        $this->assertStringNotContainsString('AKIAEXAMPLEKEY', implode("\n", $reports));

        // Run again: nothing is left to remove, and nothing is said
        $this->db()->executeStatement('update idno_upgrade_progress set completed_at = null, convert_cursor = ?', ['']);
        $again = $this->stepToTheEnd($this->bucketCopier($bucket), $progress);
        $this->assertTrue($progress->complete);
        $this->assertSame([], array_values(array_filter($again, static fn (string $line): bool => str_contains($line, 'access key and secret'))), 'not said again');
    }

    // Catches: the upgrade saying nothing about credentials it removed when the configuration holds its own (it would send the upgrader looking for a problem
    // there is not)
    public function testTheUpgradeDoesNotMentionRemovedCredentialsWhenTheConfigurationHoldsThem(): void
    {
        $this->worldSettings = ['aws_key' => 'AKIAEXAMPLEKEY', 'aws_secret' => 'wJalrEXAMPLESECRET'];
        $this->world();
        $this->fixture?->prepareNewSchema();

        $reports = $this->stepToTheEnd($this->bucketCopier($this->bucketOfTheFiles(), ['aws_key' => 'k', 'aws_secret' => 's']), $progress);

        $this->assertTrue($progress->complete);
        $this->assertSame([], array_values(array_filter($reports, static fn (string $line): bool => str_contains($line, 'access key and secret'))));
        $this->assertSame([], $this->db()->fetchFirstColumn("select name from idno_settings where name in ('aws_key', 'aws_secret')"), 'they are removed all the same');
    }

    // Catches: a bucket that cannot be reached sending the upgrader to `file_path_host` ("files not found"), or the upgrade changing records before it said so, or
    // `--without-files` not being the way through
    public function testABucketThatCannotBeReachedStopsTheUpgradeWithTheReasonAndWithoutFilesGoesOn(): void
    {
        $world = $this->world();
        $this->fixture?->prepareNewSchema();
        $bucket = $this->bucketOfTheFiles();
        $bucket->failWith = static fn (): string => 'Connection refused';

        $this->stepToTheEnd($this->bucketCopier($bucket), $progress);

        $this->assertFalse($progress->complete);
        $this->assertSame(\Idno\Upgrade\PublicMessage::uploadsUnreachable()->text, $progress->error);
        $this->assertStringContainsString(\Idno\Storage\Files\FilesCheck::UNREACHABLE, (string) $progress->errorDetail, 'the kind of failure is kept for the log');
        $this->assertSame([], $this->db()->fetchFirstColumn('select collection from idno_upgrade_progress where convert_cursor is not null'), 'nothing was converted');

        $without = $this->bucketCopier($bucket);
        $without->withoutFiles();
        $this->stepToTheEnd($without, $progress);
        $this->assertNull($progress->error);
        $this->assertTrue($progress->complete);
        $this->assertSame($world->ids['dana'], $this->document('group-post')['owner'], 'the records were converted');
        $this->assertGreaterThan(0, $without->unconvertedFiles(), 'the files that could not be marked are counted');
    }

    /**
     * The world's files, copied into an object service in memory (the layout a 1.x site keeps in a bucket: `up/<host>/a/b/c/d/<id>.file`).
     */
    private function bucketOfTheFiles(): \Tests\Unit\Storage\Files\FakeS3
    {
        $bucket = new \Tests\Unit\Storage\Files\FakeS3();
        $root = rtrim($this->uploads, '/');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file->isFile()) {
                $bucket->objects['up/' . substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        $this->assertNotSame([], $bucket->objects);

        return $bucket;
    }

    /** `a/b/c/d/<id>`: where the layout keeps a file's id */
    private function keyOf(string $id): string
    {
        return $id[0] . '/' . $id[1] . '/' . $id[2] . '/' . $id[3] . '/' . $id;
    }

    /**
     * A copier of the 1.x data that reads the uploaded files from the fake S3 bucket instead of the uploads folder.
     *
     * @param \Tests\Unit\Storage\Files\FakeS3 $bucket The fake bucket that holds the uploaded files.
     * @param array<string, mixed> $boot More of the boot configuration, over the defaults of the bucket's address and region.
     */
    private function bucketCopier(\Tests\Unit\Storage\Files\FakeS3 $bucket, array $boot = []): LegacyDataCopier
    {
        $connection = $this->db();

        return new LegacyDataCopier($connection, new MySqlDialect(), new AttributeTypeMap(), new UpgradeLock($connection), new NullLogger(), null, new UploadedFiles(new BootConfig($boot + ['uploadpath' => 's3://bucket/up/', 'aws_region' => 'us-east-1'], false), $bucket->client()), new \Idno\Upgrade\References\KnownAddresses(new BootConfig([], false)));
    }

    /**
     * Steps the copier until it is complete or stopped.
     *
     * @return list<string> every line the steps reported
     */
    private function stepToTheEnd(LegacyDataCopier $copier, ?UpgradeProgress &$progress): array
    {
        $reports = [];
        for ($i = 0; $i < 400; ++$i) {
            $progress = $copier->step(60.0);
            $reports = [...$reports, ...$progress->reports];
            if ($progress->complete || $progress->error !== null) {
                break;
            }
        }

        return $reports;
    }

    /** The MySQL checksum of the table in the world's database, to show a run left it unchanged. */
    private function checksum(string $table): string
    {
        $row = $this->db()->fetchNumeric('checksum table ' . $table . ' extended');
        $this->assertIsArray($row);

        return (string) $row[1];
    }

    // ------------------------------------------------------------------ the 1.x site and the upgrade

    private function world(): ReferenceWorld
    {
        if ($this->world === null) {
            $this->fixture = LegacyFixture::create('refs');
            $this->dbname = (string) $this->fixture->connection->getDatabase();
            $this->world = ReferenceWorld::build($this->fixture, $this->url, $this->uploads, ReferenceWorld::PASSWORD, $this->worldSettings);
        }

        return $this->world;
    }

    /**
     * A second site with the same data on another private database (and its own upload directory), for the comparison of two runs.
     */
    private function otherWorld(): ReferenceWorld
    {
        $this->otherFixture = LegacyFixture::create('refs2');
        $uploads = $this->directory . '/uploads-other/';
        mkdir($uploads, 0700);

        return ReferenceWorld::build($this->otherFixture, $this->url, $uploads);
    }

    /** The connection to the world's private database, building the world first if needed. */
    private function db(): Connection
    {
        $this->world();
        self::assertNotNull($this->fixture);

        return $this->fixture->connection;
    }

    /**
     * A copier on the connection, whose files are in the test's upload directory (of the first or of the second world).
     */
    private function copier(Connection $connection): LegacyDataCopier
    {
        $uploads = $connection === $this->fixture?->connection ? $this->uploads : $this->directory . '/uploads-other/';

        return new LegacyDataCopier($connection, new MySqlDialect(), new AttributeTypeMap(), new UpgradeLock($connection), new NullLogger(), null, new UploadedFiles(new BootConfig(['uploadpath' => $uploads], false)), new \Idno\Upgrade\References\KnownAddresses(new BootConfig([], false)));
    }

    /**
     * The upgrade as the site runs it (the schema, the indexes, the copy, the verification, the conversion), in this process.
     */
    private function upgrade(): LegacyDataCopier
    {
        $this->world();
        $connection = $this->db();
        $catalog = new SchemaCatalog($connection);
        $migrator = new SchemaMigrator($connection);
        $lock = new UpgradeLock($connection);
        $copier = $this->copier($connection);
        $state = new SchemaState(
            new BootConfig(['database' => 'mysql'], false),
            static fn (): Connection => $connection,
            static fn (): SchemaCatalog => $catalog,
            static fn (): SchemaMigrator => $migrator,
            static fn (): LegacyDataCopier => $copier,
        );
        $enabled = new \Idno\Upgrade\EnabledPlugins(new BootConfig(['alwaysplugins' => ['Status', 'Text', 'Photo']], false), $connection);
        $runner = new UpgradeRunner($state, $migrator, new IndexedFields($connection, new MySqlDialect(), $catalog), $catalog, $copier, $lock, $enabled, new NullLogger(), dirname(__DIR__, 2), 60.0);
        $runner->run(static function (string $line): void {
        });
        $this->assertTrue($copier->progress()->complete, 'the upgrade completed: ' . ($copier->progress()->error ?? ''));
        $this->assertSame(UpgradeProgress::COMPLETE, $copier->progress()->phase);

        return $copier;
    }

    /**
     * The schema and the indexes, without the copy, for the site that is stepped by hand.
     */
    private function prepare(Connection $connection): void
    {
        $this->otherFixture?->prepareNewSchema();
        $this->assertSame(0, (int) $connection->fetchOne('select count(*) from idno_entities'));
    }

    /**
     * Every record of the site as the database holds it, and the settings, in a form two sites can be compared by.
     *
     * @param ReferenceWorld $world The site whose records are read.
     * @param Connection|null $connection The database to read; the world's own when null.
     * @param list<string> $extraFiles Ids of files to include besides the world's own.
     *
     * @return array<string, mixed> The files, entities, settings and unresolved references, with the administrator's address swapped for a fixed name.
     */
    private function dump(ReferenceWorld $world, ?Connection $connection = null, array $extraFiles = []): array
    {
        $connection ??= $this->db();
        $dump = ['entities' => [], 'settings' => [], 'unresolved' => [], 'files' => []];
        $files = $world->files();
        foreach (array_merge(array_values(array_filter($world->ids, static fn (string $id): bool => preg_match('/^[0-9a-f]{32}$/', $id) === 1)), $extraFiles) as $fileId) {
            $dump['files'][$fileId] = $files->find($fileId)?->metadata;
        }
        ksort($dump['files']);
        foreach ($connection->fetchAllAssociative('select id, uuid, owner, data from idno_entities order by id') as $row) {
            $dump['entities'][] = array_map(static fn (mixed $value): mixed => is_string($value) ? $world->swapAdministrator($value) : $value, $row);
        }
        foreach ($connection->fetchAllAssociative("select name, `value` from idno_settings where name in ('closed_accounts', 'closed_account_ids', 'file_path_host') order by name") as $row) {
            $dump['settings'][] = array_map(static fn (mixed $value): mixed => is_string($value) ? $world->swapAdministrator($value) : $value, $row);
        }
        foreach ($connection->fetchAllAssociative('select collection, record_id, field, value from ' . UnresolvedReferences::TABLE . ' order by record_id, field, value') as $row) {
            $dump['unresolved'][] = array_map(static fn (mixed $value): mixed => is_string($value) ? $world->swapAdministrator($value) : $value, $row);
        }

        return $dump;
    }

    /**
     * The stored document of a record of the world, by name.
     *
     * @return array<string, mixed> The decoded stored document.
     */
    private function document(string $name): array
    {
        $data = $this->db()->fetchOne('select data from idno_entities where id = ?', [$this->world()->ids[$name]]);
        $this->assertIsString($data, $name . ' is in the site');

        return json_decode($data, true, 512, JSON_THROW_ON_ERROR);
    }

    /** The server's log text for a failure message, or an empty string when there is none. */
    private function log(): string
    {
        $file = $this->directory . '/server.log';

        return is_file($file) ? "\nserver log:\n" . substr((string) file_get_contents($file), -2500) : '';
    }

    /** A stable record id made from a name, the same each time it is asked. */
    private function idOf(string $name): string
    {
        return substr(md5('reference-world-' . $name), 0, 24);
    }

    /** A message bus that keeps the queued events sent to it. */
    private function bus(): object
    {
        return new class implements MessageBusInterface {
            /** @var list<QueuedEvent> */
            public array $sent = [];

            /** Keeps the message if it is a queued event and returns it in an envelope. */
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($message instanceof QueuedEvent) {
                    $this->sent[] = $message;
                }

                return new Envelope($message, $stamps);
            }
        };
    }

    // ------------------------------------------------------------------ the site, over HTTP

    private function startServer(): void
    {
        $root = dirname(__DIR__, 2);
        $router = $this->directory . '/router.php';
        $script = '<?php' . "\n"
            . "if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }\n"
            . "foreach (['IDNO_DBNAME', 'IDNO_URL', 'IDNO_PROXY_STRING', 'IDNO_DATABASE', 'IDNO_DBHOST', 'IDNO_DBPORT', 'IDNO_ALWAYSPLUGINS', 'IDNO_UPLOADPATH'] as \$name) { if (getenv(\$name) !== false) { \$_SERVER[\$name] = getenv(\$name); } }\n"
            . 'return require ' . json_encode($root . '/Tests/rig/router.php', JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . ";\n";
        file_put_contents($router, $script);
        try {
            $this->server = WebServer::launch($router, (int) parse_url($this->url, PHP_URL_PORT), $this->environment(), [], $root, $this->directory . '/server.log', $this->directory . '/sessions', 2, 15.0);
        } catch (\RuntimeException $e) {
            $this->fail($e->getMessage());
        }
    }

    /**
     * @return array<string, string> The environment variables for the web server and the console: the database, the site's address, the upload path and a few more.
     */
    private function environment(): array
    {
        return [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '1',
            'IDNO_DBNAME' => $this->dbname,
            'IDNO_URL' => $this->url,
            'IDNO_UPLOADPATH' => $this->uploads,
            'IDNO_TEST_RECORD_WEBSUB' => $this->directory . '/websub-events.json',
            'IDNO_PROXY_STRING' => '127.0.0.1:9',
            'TMPDIR' => sys_get_temp_dir(),
            'PATH' => (string) getenv('PATH'),
        ];
    }

    /**
     * Runs `bin/console` with the arguments in a subprocess with the site's environment.
     *
     * @param string ...$arguments The command and its arguments.
     *
     * @return array{0: int, 1: string, 2: string} The exit code, the standard output and the standard error.
     */
    private function console(string ...$arguments): array
    {
        $root = dirname(__DIR__, 2);
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=22527', ...WebServer::sessionArguments($this->directory . '/sessions'), '-d', 'display_errors=stderr', '-d', 'log_errors=0', $root . '/bin/console', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $root,
            $this->environment(),
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /**
     * A GET request to the site's address for the path, as a browser asking for a page, with the session cookie when there is one.
     *
     * @param string $path The address below the site's URL.
     * @param string|null $cookie The session cookie to send (`name=value`), or none.
     *
     * @return array{status: int, headers: array<string, string>, body: string} The status, the response headers by lower-case name and the body.
     */
    private function get(string $path, ?string $cookie = null): array
    {
        return $this->send('GET', $path, ['Accept: text/html'] + ($cookie === null ? [] : [1 => 'Cookie: ' . $cookie]));
    }

    /**
     * Sends a request to the site with curl, without following redirects, and returns what came back.
     *
     * @param string $method The HTTP method.
     * @param string $path The address below the site's URL.
     * @param list<string> $headers The request header lines, such as `Accept: text/html`.
     * @param string|null $body The request body, or none.
     *
     * @return array{status: int, headers: array<string, string>, body: string} The status, the response headers by lower-case name and the body.
     */
    private function send(string $method, string $path, array $headers = [], ?string $body = null): array
    {
        $handle = curl_init(rtrim($this->url, '/') . $path);
        $this->assertInstanceOf(\CurlHandle::class, $handle);
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_HTTPHEADER => array_values($headers),
            CURLOPT_TIMEOUT => 120,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $raw = (string) curl_exec($handle);
        $size = (int) curl_getinfo($handle, CURLINFO_HEADER_SIZE);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $parsed = [];
        foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsed[strtolower(trim($name))] = trim($value);
            }
        }

        return ['status' => $status, 'headers' => $parsed, 'body' => (string) substr($raw, $size)];
    }

    /**
     * Logs a member of the world in through the login form and returns the session cookie (`name=value`).
     */
    private function logIn(string $handle): string
    {
        $password = ReferenceWorld::PASSWORD;
        $form = $this->get('/session/login');
        $this->assertSame(200, $form['status'], substr($form['body'], 0, 1500));
        $cookie = $this->cookie($form);
        $this->assertNotNull($cookie);
        $login = $this->send('POST', '/session/login', ['Accept: text/html', 'Cookie: ' . $cookie, 'Content-Type: application/x-www-form-urlencoded'], http_build_query($this->token($form['body']) + ['email' => $handle, 'password' => $password]));
        $this->assertSame(302, $login['status'], substr($login['body'], 0, 1500));

        return $this->cookie($login) ?? $cookie;
    }

    /**
     * The session cookie (`name=value`) that the answer sets, or null if it sets none or deletes it.
     *
     * @param array{headers: array<string, string>} $answer A response as get() or send() gives it.
     */
    private function cookie(array $answer): ?string
    {
        $header = $answer['headers']['set-cookie'] ?? '';

        return preg_match('/^([A-Za-z0-9_]+)=([^;\s]+)/', $header, $m) === 1 && $m[2] !== 'deleted' ? $m[1] . '=' . $m[2] : null;
    }

    /**
     * The three signed token fields of the login form in the page, by name.
     *
     * @param string $html The body of the login page.
     *
     * @return array<string, string> The `__bTs`, `__bTk` and `__bTa` values by name; the test fails when the form is not found.
     */
    private function token(string $html): array
    {
        foreach (preg_split('/<form\b/i', $html) ?: [] as $form) {
            if (preg_match('/^[^>]*action="[^"]*session\/login"/', $form) !== 1) {
                continue;
            }
            $fields = [];
            foreach (['__bTs', '__bTk', '__bTa'] as $field) {
                if (preg_match('/name="' . $field . '" value="([^"]*)"/', $form, $m) === 1) {
                    $fields[$field] = html_entity_decode($m[1], ENT_QUOTES);
                }
            }
            if (count($fields) === 3) {
                return $fields;
            }
        }
        $this->fail('No signed login form in the page.');
    }
}
