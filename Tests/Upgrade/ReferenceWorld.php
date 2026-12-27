<?php

declare(strict_types=1);

namespace Tests\Upgrade;

use Doctrine\DBAL\Connection;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;

/**
 * A small 1.x site, written the way 1.x stored it (release 1.9 where that differs), with every kind of reference the upgrade turns into a record id: members (three
 * closed, one in a group, one banned), a group, posts that name their owner and their audience by public id, files the posts attach (a dev-era file that names
 * its post, an older file that names none), a like, an ActivityPub follower, an issued token, an invitation, a reserved handle, a member's follows (in the
 * shapes of 2014 and of today), a real serialized WebSub pending list and the secrets of a verified subscription, the records 1.9 keeps about closed accounts
 * (a mark of the closed account, the member's own closing time, a deletion that is still running with its queued `account/remove` event), records of the
 * plugins this code does not have yet (a moderation case, a portfolio), a pending `activitypub/deliver` event, and references that name no record or name
 * one only by another spelling.
 *
 * Every id is derived from its name, so two worlds built on two databases hold the same data apart from the administrator, whose id insertSite() chooses at
 * random (the two are told apart by swapping that id for a word: see swapAdministrator()).
 */
final class ReferenceWorld
{
    public const PASSWORD = 'a-password-for-the-test-members';

    /** The secret Dana gave a hub for her subscription to Bob's feed, and the feed and the hub. */
    public const SECRET = 'a-secret-dana-gave-the-hub-0123456789abcdef0123456789abcdef';

    public const FEED = 'https://bob.example/feed';

    public const HUB = 'https://hub.example/';

    /** The class of a plugin this code does not have (1.9's moderation), whose records name members by public id. */
    public const CASE_CLASS = 'IdnoPlugins\\Moderation\\Entities\\ModerationCase';

    /** A hash of PASSWORD, made once so that two worlds hold the same bytes. */
    private const HASH = '$2y$04$TC7AHMEpgtJVWLXKpa/60OBYKJyuqRurQ3.pG2qw9u5AOMnoQyQai';

    /** @var array<string, string> the ids by name */
    public array $ids = [];

    public string $administrator = '';

    public string $administratorPost = '';

    /** Takes the fixture the records are written with, the site's address and the upload directory; `build()` is the way to make a world. */
    private function __construct(
        public readonly LegacyFixture $fixture,
        public readonly string $url,
        public readonly string $uploads,
    )
    {
    }

    /**
     * Build the world in a 1.x database: write every record of it.
     *
     * @param LegacyFixture $fixture the 1.x database to write to
     * @param string $url     the site's address (with its trailing slash): the public ids start with it
     * @param string $uploads the upload directory the files are written to, in the folder named after the site
     * @param string $administratorPassword the administrator's password
     * @param array<string, mixed> $settings more settings of the 1.x configuration
     * @return self the world that was written
     */
    public static function build(LegacyFixture $fixture, string $url, string $uploads, string $administratorPassword = self::PASSWORD, array $settings = []): self
    {
        $world = new self($fixture, $url, $uploads);
        $world->write($administratorPassword, $settings);

        return $world;
    }

    /**
     * The public id of a record by name.
     */
    public function uuid(string $name): string
    {
        return $this->url . 'view/' . $this->ids[$name];
    }

    /**
     * The folder of the upload directory the site's files are in.
     */
    public function folder(): string
    {
        return str_replace('www.', '', (string) parse_url($this->url, PHP_URL_HOST));
    }

    /** The file store of the site's folder in the upload directory. */
    public function files(): FileStore
    {
        return new FileStore(FilesystemFactory::fromConfig(['uploadpath' => $this->uploads]), $this->folder());
    }

    /**
     * Text with the administrator's random ids replaced by words, to compare two worlds.
     */
    public function swapAdministrator(string $text): string
    {
        // (and the administrator's password hash, which insertSite() salts at random)
        $text = (string) preg_replace('/\$2y\$12\$[^"]+/', 'HASH', $text);

        return str_replace([$this->administrator, $this->administratorPost], ['ADMINISTRATOR', 'ADMINISTRATOR-POST'], $text);
    }

    /**
     * Write the whole 1.x site: the administrator, the members, the group, the files, the posts and the other records.
     *
     * @param string $administratorPassword the administrator's password
     * @param array<string, mixed> $settings more settings for the 1.x configuration
     */
    private function write(string $administratorPassword, array $settings = []): void
    {
        $site = $this->fixture->insertSite($this->url, 'alice', ['Status', 'Text', 'Photo'], $administratorPassword, 'Twenty26', $settings);
        $this->administrator = $site['user'];
        $this->administratorPost = $site['post'];
        $this->ids['alice'] = $site['user'];
        $this->ids['alice-post'] = $site['post'];

        foreach (['bob', 'carol', 'dana', 'erin', 'frank', 'gina'] as $handle) {
            $this->member($handle);
        }
        $this->ids['team'] = $this->id('team');
        $this->put('team', 'Idno\\Entities\\AccessGroup', ['title' => 'The team', 'read' => [$this->uuid('dana'), $this->uuid('bob')], 'write' => [], 'admin' => [$this->uuid('dana')]], owner: 'dana', access: 'SITE');

        // The files: the one of a public post (a dev-era file that names its post), the one of a members-only post, and an older file that names none
        $this->ids['file-public'] = $this->fileId('public');
        $this->ids['file-members'] = $this->fileId('members');
        $this->ids['file-old'] = $this->fileId('old');
        $this->ids['file-thumb'] = $this->fileId('thumb');

        $this->post('group-post', 'dana', $this->uuid('team'), ['body' => 'A post for the team.']);
        $this->post('public-file-post', 'alice', 'PUBLIC', ['body' => 'A public post with a picture.', 'attachments' => [['_id' => $this->ids['file-public'], 'url' => $this->url . 'file/' . $this->ids['file-public'] . '/a.png']]]);
        $this->post('members-file-post', 'alice', 'SITE', ['body' => 'A members-only post with a picture.', 'attachments' => [['_id' => $this->ids['file-members'], 'url' => $this->url . 'file/' . $this->ids['file-members'] . '/b.png']]]);
        $this->post('closed-post', 'carol', 'PUBLIC', ['body' => 'A post of an account that was closed.']);
        $this->post('closed-unmarked-post', 'erin', 'PUBLIC', ['body' => 'A post of an account that was closed with no mark.']);
        $this->post('closed-unflagged-post', 'frank', 'PUBLIC', ['body' => 'A post of an account whose mark was made before its closing time was.']);
        $this->closedAccounts();
        $this->post('photo', 'alice', 'PUBLIC', ['body' => 'A photo with a thumbnail.', 'attachments' => [['_id' => $this->ids['file-old']]], 'thumbs_small' => [['id' => $this->ids['file-thumb']]]], 'IdnoPlugins\\Photo\\Photo');

        // A post with a comment Bob made on the site (an address of the old layout as its key, his profile address as its author) and one a remote page sent
        $comment = $this->url . '2023/an-annotated-note/annotations/' . md5('bobs comment');
        $this->post('annotated-post', 'alice', 'PUBLIC', ['body' => 'A post with comments.', 'annotations' => ['reply' => [
            $comment => ['permalink' => $comment, 'owner_name' => 'Bob', 'owner_url' => $this->url . 'profile/bob', 'owner_image' => $this->url . 'file/bobs-photo/me.png', 'content' => 'Bob wrote this', 'time' => 1_700_000_900, 'title' => ''],
            $this->url . '2023/an-annotated-note/annotations/' . md5('a mention') => ['permalink' => 'https://remote.example/reply/1', 'owner_name' => 'Remy', 'owner_url' => $this->url . 'profile/bob', 'owner_image' => '', 'content' => 'A page that names Bob', 'time' => 1_700_000_901, 'title' => ''],
        ]]]);

        // What names no record, or names one by another spelling: left as it was, and listed
        $this->post('orphan-post', $this->url . 'view/' . $this->id('nobody') . '<b>x</b>', 'PUBLIC', ['body' => 'The owner is gone.']);
        $this->post('case-post', strtoupper($this->uuid('bob')), 'PUBLIC', ['body' => 'The owner is spelled in capitals.']);
        $this->post('scheme-post', 'alice', str_starts_with($this->url, 'https') ? 'http' . substr($this->uuid('bob'), 5) : 'https' . substr($this->uuid('bob'), 4), ['body' => 'The audience is spelled with another scheme.']);
        $this->post('control-post', 'alice', "https://elsewhere.example/view/x\nINJECTED", ['body' => 'The audience holds a line break.']);

        $this->put('like', 'IdnoPlugins\\Like\\Like', ['object_context_uuid' => $this->uuid('public-file-post'), 'title' => 'A like'], owner: 'bob');
        $this->put('follower', 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower', ['user_uuid' => $this->uuid('dana'), 'actor' => 'https://remote.example/users/a', 'inbox' => 'https://remote.example/inbox'], owner: 'dana');
        $this->put('token', 'IdnoPlugins\\IndiePub\\Entities\\IssuedToken', ['user_uuid' => $this->uuid('bob'), 'token' => 'the-token-text', 'scope' => 'create'], owner: 'bob');
        $this->put('invitation', 'Idno\\Entities\\Invitation', ['invited_by' => $this->uuid('alice'), 'email' => 'new@example.com', 'code' => 'abc'], owner: 'alice');
        $this->put('handle', 'Idno\\Entities\\ReservedHandle', ['handle' => 'carol', 'display' => 'Carol', 'account_uuid' => $this->uuid('carol'), 'slug' => 'account-record-' . md5('handle')], owner: $this->url . 'accounts', access: 'ACCOUNT_RECORD');

        // The follows: today's shape (public ids as keys), the 2014 one (public ids as values) and a follow of nobody
        $this->update('alice', ['following' => [$this->uuid('bob') => ['name' => 'Bob'], $this->url . 'view/' . $this->id('gone') => ['name' => 'Gone']]]);
        $this->update('dana', ['following' => [$this->uuid('bob'), $this->uuid('carol')], 'pubsub_pending' => self::pending([$this->uuid('bob')])]);

        // A subscription Dana made to Bob's feed that a hub verified: the secret she gave the hub is kept under Bob's public id (the other is one of a member who is gone)
        $this->update('bob', ['pubsub_self' => self::FEED, 'pubsub_hub' => self::HUB]);
        $this->update('dana', ['pubsub_secrets' => [$this->uuid('bob') => self::SECRET, $this->url . 'view/' . $this->id('gone') => 'the-secret-of-a-member-who-is-gone']]);

        // A member banned on 1.9 by an administrator, and the records of the plugins this code does not have yet
        $this->update('gina', ['banned' => 1_700_000_600, 'ban_reason' => 'spam', 'banned_by' => $this->uuid('alice'), 'ban_hides_profile' => false]);
        $this->put('case', self::CASE_CLASS, $this->caseFields(), owner: $this->url . 'moderation', access: 'MODERATION');
        $this->moderationRecords();
        $this->put('portfolio', 'IdnoPlugins\\Portfolios\\Portfolio', ['portfolio_slug' => 'best', 'items' => [$this->uuid('public-file-post'), $this->uuid('group-post')], 'title' => 'The best'], owner: 'alice');

        $this->event();
        $this->writeFiles();
    }

    /**
     * Adds a crowd of small posts (owners and audiences by public id, rotating over three members and the group), of which `$withFiles` attach a file: every
     * seventh of those files is not in the folder, the odd ones are dev-era files that name their post and the even ones are older files that name none.
     * Enough records for the conversion to take several batches, and enough files for one batch to stop at its limit of files.
     *
     * @return list<string> the ids of the files that were written
     */
    public function addCrowd(int $posts, int $withFiles): array
    {
        $owners = ['bob', 'dana', 'alice'];
        $every = max(1, intdiv($posts, max(1, $withFiles)));
        $store = $this->files();
        $written = [];
        $attached = 0;
        for ($i = 0; $i < $posts; ++$i) {
            $name = 'crowd-' . $i;
            $access = ['PUBLIC', 'SITE', $this->uuid('team')][$i % 3];
            $fields = ['body' => 'Post number ' . $i];
            $file = null;
            if ($i % $every === 0 && $attached < $withFiles) {
                $file = $this->fileId('crowd-' . $i);
                $fields['attachments'] = [['_id' => $file]];
                ++$attached;
            }
            $this->post($name, $owners[$i % 3], $access, $fields);
            if ($file !== null && $attached % 7 !== 0) {
                $stream = fopen('php://memory', 'r+');
                fwrite($stream, 'the bytes of ' . $name);
                rewind($stream);
                $store->storeAs($file, $stream, ['filename' => $name . '.png', 'mime_type' => 'image/png'] + ($attached % 2 === 1 ? ['attached_entity' => $this->uuid($name)] : []));
                fclose($stream);
                $written[] = $file;
            }
        }

        return $written;
    }

    /**
     * A WebSub pending list as the previous release stored it.
     *
     * @param list<string> $subscribe the entries (public ids of subscriptions) waiting on a hub's verification
     * @return string the list, serialized
     */
    public static function pending(array $subscribe): string
    {
        $pending = new \stdClass();
        $pending->subscribe = $subscribe;
        $pending->unsubscribe = [];
        $pending->at = [];
        foreach ($subscribe as $entry) {
            $pending->at['subscribe:' . $entry] = 1_700_000_000;
        }

        return serialize($pending);
    }

    /**
     * Insert a member of the world by handle, with an id made from the handle.
     *
     * @param string $handle the member's handle
     */
    private function member(string $handle): void
    {
        $this->ids[$handle] = $this->id($handle);
        $this->fixture->insert('entities', [
            '_id' => $this->ids[$handle],
            'uuid' => $this->url . 'view/' . $this->ids[$handle],
            'entity_subtype' => 'Idno\\Entities\\User',
            'handle' => $handle,
            'email' => $handle . '@example.com',
            'password' => self::HASH,
            'title' => ucfirst($handle),
            'access' => 'PUBLIC',
            'publish_status' => 'published',
            'created' => 1_700_000_100,
            'updated' => 1_700_000_100,
        ]);
    }

    /**
     * Insert a post of the world.
     *
     * @param string $name the post's name in the world
     * @param string $owner the owner's handle
     * @param string $access the access the post is stored with: `PUBLIC`, `SITE`, or the public id of a group
     * @param array<string, mixed> $fields the post's fields
     * @param string $class the entity class stored for it
     */
    private function post(string $name, string $owner, string $access, array $fields, string $class = 'IdnoPlugins\\Status\\Status'): void
    {
        $this->put($name, $class, $fields, $owner, $access);
    }

    /**
     * Insert a record of the world, with the fields a 1.x entity had.
     *
     * @param string $name the record's name in the world
     * @param string $class the entity class stored for it
     * @param array<string, mixed> $fields the record's own fields, which replace the defaults of the same name
     * @param string               $owner     the name of the owner, or, when it holds a slash, the public id to store
     * @param string $access the access the record is stored with
     */
    private function put(string $name, string $class, array $fields, string $owner = '', string $access = 'PUBLIC'): void
    {
        $this->ids[$name] ??= $this->id($name);
        $stored = $owner === '' ? '' : (str_contains($owner, '/') ? $owner : $this->uuid($owner));
        $this->fixture->insert('entities', [
            '_id' => $this->ids[$name],
            'uuid' => $this->url . 'view/' . $this->ids[$name],
            'entity_subtype' => $class,
            'owner' => $stored,
            'access' => $access,
            'publish_status' => 'published',
            'created' => 1_700_000_200 + count($this->ids),
            'updated' => 1_700_000_200 + count($this->ids),
        ] + $fields);
    }

    /**
     * A change to a record already written (a rewrite of the stored document and its metadata rows).
     *
     * @param string $name the record's name in the world
     * @param array<string, mixed> $fields the fields to set, over the ones the record has
     */
    private function update(string $name, array $fields): void
    {
        $table = $this->fixture->connection->quoteSingleIdentifier('entities');
        $contents = (string) $this->fixture->connection->fetchOne('select contents from ' . $table . ' where _id = ?', [$this->ids[$name]]);
        $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $this->fixture->connection->executeStatement('delete from ' . $table . ' where _id = ?', [$this->ids[$name]]);
        $this->fixture->connection->executeStatement('delete from `entities_search` where _id = ?', [$this->ids[$name]]);
        $this->fixture->insert('entities', $fields + $document);
    }

    /**
     * What release 1.9 keeps about closed accounts. Carol's deletion is still running: she is closed (her closing time, a claim of the job that was removing
     * her content, her mark) and the queue still holds the `account/remove` event. Erin was closed and has no mark; Frank has a mark and no closing time of
     * his own; a third mark names no member (its account was deleted by a job that stopped before it took the mark away).
     */
    private function closedAccounts(): void
    {
        $this->update('carol', ['account_closed' => 1_700_000_500, 'account_removing_until' => 1_700_000_800, 'account_removing_by' => 'the-claim-of-a-job']);
        $this->update('erin', ['account_closed' => 1_700_000_501]);
        $mark = fn (string $name, string $account) => $this->put($name, 'Idno\\Entities\\ClosedAccount', ['account_uuid' => $account, 'slug' => 'account-record-' . md5($name)], owner: $this->url . 'accounts', access: 'ACCOUNT_RECORD');
        $mark('mark-carol', $this->uuid('carol'));
        $mark('mark-frank', $this->uuid('frank'));
        $mark('mark-gone', $this->url . 'view/' . $this->id('deleted-account'));
        $this->put('removal', 'Idno\\Entities\\AsynchronousQueuedEvent', [
            'queue' => 'default',
            'event' => 'account/remove',
            'eventData' => serialize(['uuid' => $this->uuid('carol')]),
            'runAsContext' => '',
            'complete' => false,
            'queuedTs' => 1_700_000_600,
        ]);
    }

    /**
     * A moderation case as 1.9 stored it: the post it is about, the member it is about, who resolved it and who wrote a note.
     *
     * @return array<string, mixed> the fields of a case, to store with `put()`
     */
    public function caseFields(): array
    {
        return [
            'target_type' => 'post',
            'target_uuid' => $this->uuid('public-file-post'),
            'target_key' => sha1("post\n" . $this->uuid('public-file-post') . "\n"),
            'subject_uuid' => $this->uuid('bob'),
            'status' => 'resolved',
            'outcome' => 'dismissed',
            'resolved_by' => $this->uuid('alice'),
            'notes' => [['time' => 1_700_000_700, 'by' => $this->uuid('alice'), 'by_name' => 'Alice', 'text' => 'Nothing to do.']],
            'reviewed_mailed' => [sha1($this->uuid('dana')) => 'none'],
            'slug' => 'moderation-' . md5('case'),
        ];
    }

    /**
     * The rest of what 1.9's moderation plugin stored: a case about a comment (the comment's address as its local key, the removed comment kept with it), a case about a
     * member, a report and a log entry. All name members and posts by public id.
     */
    private function moderationRecords(): void
    {
        $comment = $this->commentAddress();
        $post = $this->uuid('annotated-post');
        $site = $this->url . 'moderation';
        $this->put('case-comment', self::CASE_CLASS, [
            'target_type' => 'comment',
            'target_uuid' => $post,
            'target_local' => $comment,
            'target_key' => sha1("comment\n" . $post . "\n" . $comment),
            'subject_uuid' => $this->uuid('bob'),
            'status' => 'resolved',
            'outcome' => 'removed',
            'resolved_by' => $this->uuid('alice'),
            'kept_comment' => ['subtype' => 'reply', 'local' => $comment, 'annotation' => ['permalink' => $comment, 'owner_name' => 'Bob', 'owner_url' => $this->url . 'profile/bob', 'owner_image' => '', 'content' => 'Bob wrote this', 'time' => 1_700_000_900, 'title' => '']],
            'snapshot' => ['url' => $comment, 'author_url' => $this->url . 'profile/bob', 'text' => 'Bob wrote this'],
            'reviewed_mailed' => [sha1($this->uuid('dana')) => 'action', sha1($this->uuid('carol')) => 'none', sha1($this->url . 'view/' . $this->id('nobody')) => 'none'],
            'slug' => 'moderation-' . md5('case-comment'),
        ], owner: $site, access: 'MODERATION');
        $this->put('case-member', self::CASE_CLASS, [
            'target_type' => 'profile',
            'target_uuid' => $this->uuid('bob'),
            'target_key' => sha1("profile\n" . $this->uuid('bob') . "\n"),
            'subject_uuid' => $this->uuid('bob'),
            'status' => 'open',
            'outcome' => '',
            'notes' => [['time' => 1_700_000_710, 'by' => $this->uuid('alice'), 'by_name' => 'Alice', 'text' => 'Looking.'], ['time' => 1_700_000_711, 'by' => $this->url . 'view/' . $this->id('nobody'), 'by_name' => 'Gone', 'text' => 'Older note.']],
            'slug' => 'moderation-' . md5('case-member'),
        ], owner: $site, access: 'MODERATION');
        $this->put('report', 'IdnoPlugins\\Moderation\\Entities\\Report', [
            'case_id' => $this->ids['case'],
            'reporter_uuid' => $this->uuid('dana'),
            'reason' => 'spam',
            'description' => 'It is spam.',
            'slug' => 'moderation-' . md5('report'),
        ], owner: $site, access: 'MODERATION');
        $this->put('log', 'IdnoPlugins\\Moderation\\Entities\\LogEntry', [
            'action' => 'dismissed',
            'case_id' => $this->ids['case'],
            'actor_uuid' => $this->uuid('alice'),
            'subject_uuid' => $this->uuid('bob'),
            'slug' => 'moderation-' . md5('log'),
        ], owner: $site, access: 'MODERATION');
    }

    /** The address 1.9 stored Bob's comment under (the key of the annotation, and what a moderation case named it by). */
    public function commentAddress(): string
    {
        return $this->url . '2023/an-annotated-note/annotations/' . md5('bobs comment');
    }

    /**
     * The queued event of the previous queue that a site running ActivityPub delivery has waiting: it runs as a member and names another by public id.
     */
    private function event(): void
    {
        $this->put('event', 'Idno\\Entities\\AsynchronousQueuedEvent', [
            'queue' => 'default',
            'event' => 'activitypub/deliver',
            'eventData' => serialize(['user_uuid' => $this->uuid('dana'), 'activity' => ['type' => 'Create'], 'inbox' => 'https://remote.example/inbox']),
            'runAsContext' => $this->uuid('dana'),
            'complete' => false,
            'queuedTs' => 1_700_000_300,
        ]);
    }

    /**
     * Writes the files to the upload directory as 1.x did: the dev-era ones (the public post's and the members-only post's) name their post by public id, the
     * older one (the photo's) names none.
     */
    private function writeFiles(): void
    {
        $store = $this->files();
        $files = [
            'file-public' => ['filename' => 'a.png', 'mime_type' => 'image/png', 'attached_entity' => $this->uuid('public-file-post')],
            'file-members' => ['filename' => 'b.png', 'mime_type' => 'image/png', 'attached_entity' => $this->uuid('members-file-post')],
            'file-old' => ['filename' => 'c.png', 'mime_type' => 'image/png'],
            'file-thumb' => ['filename' => 'd.png', 'mime_type' => 'image/png'],
        ];
        foreach ($files as $name => $metadata) {
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, 'the bytes of ' . $name);
            rewind($stream);
            $store->storeAs($this->ids[$name], $stream, $metadata);
            fclose($stream);
        }
    }

    /**
     * An id for a record, the same each time for the same name.
     *
     * @param string $name the record's name in the world
     * @return string a 24-character id
     */
    private function id(string $name): string
    {
        return substr(md5('reference-world-' . $name), 0, 24);
    }

    /**
     * An id for a stored file, the same each time for the same name.
     *
     * @param string $name the file's name in the world
     * @return string a 32-character id
     */
    private function fileId(string $name): string
    {
        return md5('reference-world-file-' . $name);
    }
}
