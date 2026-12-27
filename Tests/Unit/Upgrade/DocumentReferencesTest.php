<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Identity\SiteAddresses;
use Idno\Upgrade\References\DocumentReferences;
use Idno\Upgrade\References\MemberDirectory;
use Idno\Upgrade\References\ReferenceMap;
use PHPUnit\Framework\TestCase;

/**
 * The conversion of one document's references, from public ids to record ids, over a map of known answers.
 */
final class DocumentReferencesTest extends TestCase
{
    private const ADA_URL = 'https://example.test/profile/ada';

    private const ADA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const BO_URL = 'https://example.test/profile/bo';

    private const BO = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    private const CLUB_URL = 'https://example.test/group/club';

    private const CLUB = 'cccccccccccccccccccccccccccccccc';

    /** The reference map of the test: the profile address and the id of Ada, Bo (a remote user) and the Club group, each found by either. */
    private function map(): ReferenceMap
    {
        return ReferenceMap::of([
            self::ADA_URL => ['id' => self::ADA, 'type' => 'user'],
            self::ADA => ['id' => self::ADA, 'type' => 'user'],
            self::BO_URL => ['id' => self::BO, 'type' => 'remote_user'],
            self::BO => ['id' => self::BO, 'type' => 'remote_user'],
            self::CLUB_URL => ['id' => self::CLUB, 'type' => 'access_group'],
            self::CLUB => ['id' => self::CLUB, 'type' => 'access_group'],
        ]);
    }

    // Catches: a post, its readers or its group keeping the public id after the upgrade, so that the owner stops being found by id.
    public function testOwnerAccessAndGroupListsBecomeIds(): void
    {
        $post = DocumentReferences::convert(['entity_subtype' => 'IdnoPlugins\Status\Status', 'owner' => self::ADA_URL, 'access' => self::CLUB_URL], $this->map());
        self::assertTrue($post->changed);
        self::assertSame(self::ADA, $post->document['owner']);
        self::assertSame(self::CLUB, $post->document['access']);
        self::assertSame([], $post->unresolved);

        $group = DocumentReferences::convert([
            'entity_subtype' => 'Idno\Entities\AccessGroup',
            'owner' => self::ADA_URL,
            'read' => [self::ADA_URL, 2 => self::BO_URL],
            'write' => [self::ADA_URL],
            'admin' => [self::ADA_URL],
        ], $this->map());
        self::assertSame([self::ADA, 2 => self::BO], $group->document['read'], 'the keys of a list stay');
        self::assertSame([self::ADA], $group->document['write']);
        self::assertSame([self::ADA], $group->document['admin']);

        $words = DocumentReferences::convert(['entity_subtype' => 'IdnoPlugins\Status\Status', 'owner' => self::ADA, 'access' => 'PUBLIC'], $this->map());
        self::assertFalse($words->changed, 'PUBLIC and an id already there are left as they are');
    }

    // Catches: a reference that names nothing (or the wrong kind) being guessed at or dropped, instead of left as it was and listed.
    public function testAValueThatNamesNoRecordIsLeftAndReported(): void
    {
        $post = DocumentReferences::convert([
            'entity_subtype' => 'IdnoPlugins\Status\Status',
            'owner' => 'https://example.test/profile/gone',
            'access' => self::CLUB_URL . '/',
        ], $this->map());
        self::assertFalse($post->changed);
        self::assertSame('https://example.test/profile/gone', $post->document['owner']);
        self::assertSame(self::CLUB_URL . '/', $post->document['access']);
        self::assertSame([
            ['field' => 'owner', 'value' => 'https://example.test/profile/gone'],
            ['field' => 'access', 'value' => self::CLUB_URL . '/'],
        ], $post->unresolved);

        $wrongKind = DocumentReferences::convert(['entity_subtype' => 'IdnoPlugins\Status\Status', 'owner' => self::CLUB_URL], $this->map());
        self::assertSame(self::CLUB_URL, $wrongKind->document['owner'], 'a group is no owner');
        self::assertSame([['field' => 'owner', 'value' => self::CLUB_URL]], $wrongKind->unresolved);

        $deleted = DocumentReferences::convert(['entity_subtype' => 'Idno\Entities\ReservedHandle', 'account_uuid' => 'https://example.test/profile/deleted'], $this->map());
        self::assertSame([], $deleted->unresolved, 'a reserved handle of a deleted account is the expected state');
        self::assertSame('https://example.test/profile/deleted', $deleted->document['account_uuid']);
    }

    // Catches: a second run over a converted document rewriting it (a write on every record for ever).
    public function testConvertingAConvertedDocumentChangesNothing(): void
    {
        $once = DocumentReferences::convert([
            'entity_subtype' => 'Idno\Entities\User',
            'owner' => self::ADA_URL,
            'following' => [self::BO_URL => ['name' => 'Bo']],
            'pubsub_pending' => 'O:8:"stdClass":0:{}',
        ], $this->map());
        $twice = DocumentReferences::convert($once->document, $this->map());
        self::assertFalse($twice->changed);
        self::assertSame($once->document, $twice->document);
        self::assertSame([], $twice->unresolved);

        $like = DocumentReferences::convert(['entity_subtype' => 'IdnoPlugins\Like\Like', 'object_context_uuid' => self::ADA_URL], $this->map());
        self::assertSame(['entity_subtype' => 'IdnoPlugins\Like\Like', 'object_context_id' => self::ADA], $like->document, 'the renamed key replaces the old one');
        self::assertFalse(DocumentReferences::convert($like->document, $this->map())->changed);
    }

    // Catches: a member's follows being lost or kept under the public id, and a WebSub wait that expires in a day being carried into the new site.
    public function testAFollowingMapIsReKeyedAndAPendingWebSubListIsCleared(): void
    {
        $member = DocumentReferences::convert([
            'entity_subtype' => 'Idno\Entities\User',
            'following' => [
                self::BO_URL => ['name' => 'Bo', 'url' => self::BO_URL],
                'https://example.test/profile/gone' => ['name' => 'Gone'],
                self::ADA_URL => ['name' => 'Ada'],
            ],
            'pubsub_pending' => 'O:8:"stdClass":1:{s:9:"subscribe";a:1:{i:0;s:5:"x";}}',
        ], $this->map());
        self::assertSame([self::BO, 'https://example.test/profile/gone', self::ADA], array_keys($member->document['following']), 'the order stays');
        self::assertSame(['name' => 'Bo', 'url' => self::BO_URL], $member->document['following'][self::BO]);
        self::assertArrayNotHasKey('pubsub_pending', $member->document);
        self::assertSame([['field' => 'following', 'value' => 'https://example.test/profile/gone']], $member->unresolved);

        $old = DocumentReferences::convert(['entity_subtype' => 'Idno\Entities\User', 'following' => [self::BO_URL, self::ADA_URL]], $this->map());
        self::assertSame([self::BO, self::ADA], $old->document['following'], 'a list of public ids as values is converted in place');
    }

    // Catches: the lookup for a batch missing a value a document holds, so that it is looked up one record at a time or not at all.
    public function testEveryValueToLookUpIsAskedForOnce(): void
    {
        $values = DocumentReferences::valuesIn([
            'entity_subtype' => 'Idno\Entities\User',
            'owner' => self::ADA_URL,
            'access' => 'PUBLIC',
            'following' => [self::BO_URL => [], 3 => self::ADA_URL],
        ]);
        sort($values);
        self::assertSame([self::ADA_URL, self::BO_URL], $values, 'a user is its own owner, PUBLIC is no reference');
    }

    /**
     * Catches: an upgraded member's comments no longer recognised as theirs (cannot edit or delete them).
     */
    public function testAMadeHereCommentOnAnOldAddressIsMatchedToItsMember(): void
    {
        $addresses = new SiteAddresses('https://new.example/', ['http://old.example/']);
        $map = ReferenceMap::of([], MemberDirectory::of([
            ['id' => self::ADA, 'handle' => 'ada', 'created' => 1000],
            ['id' => self::BO, 'handle' => 'Bo', 'created' => 1000],
            ['id' => self::CLUB, 'handle' => 'bo', 'created' => 1000],
            ['id' => 'dddddddddddddddddddddddddddddddd', 'handle' => 'shut', 'created' => 1000],
            ['id' => 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee', 'handle' => 'late', 'created' => 5000],
        ], ['dddddddddddddddddddddddddddddddd']));
        $made = static fn (string $owner, bool $madeHere = true, int $time = 2000): array => [
            'permalink' => 'http://old.example/2025/note/annotations/abc',
            'owner_name' => 'Somebody',
            'owner_url' => $owner,
            'owner_image' => 'http://old.example/file/f1/me.png',
            'content' => 'Hello',
            'time' => $time,
            'title' => '',
            'made_here' => $madeHere,
        ];
        $document = [
            'entity_subtype' => 'IdnoPlugins\Status\Status',
            'annotations' => ['reply' => [
                'http://old.example/2025/note/annotations/a1' => $made('http://old.example/profile/ada'),
                'http://old.example/2025/note/annotations/a2' => $made('https://new.example/profile/ada'),
                'http://old.example/2025/note/annotations/r1' => $made('https://remote.example/ada'),
                'http://old.example/2025/note/annotations/w1' => $made('http://old.example/profile/ada', false),
                'http://old.example/2025/note/annotations/g1' => $made('http://old.example/profile/gone'),
                'http://old.example/2025/note/annotations/b1' => $made('http://old.example/profile/bo'),
                'http://old.example/2025/note/annotations/c1' => $made('http://old.example/profile/shut'),
                'http://old.example/2025/note/annotations/l1' => $made('http://old.example/profile/late'),
                'http://old.example/2025/note/annotations/p1' => $made('http://elsewhere.example/profile/ada'),
            ]],
        ];

        $converted = DocumentReferences::convert($document, $map, $addresses);
        $replies = $converted->document['annotations']['reply'];

        self::assertTrue($converted->changed);
        foreach (['a1', 'a2'] as $key) {
            $comment = $replies['http://old.example/2025/note/annotations/' . $key];
            self::assertSame(self::ADA, $comment['owner_id'], 'her profile address under any address and scheme the site had names her');
            self::assertArrayNotHasKey('owner_url', $comment, 'no address of the site is kept');
            self::assertArrayNotHasKey('owner_image', $comment);
            self::assertSame('Somebody', $comment['owner_name'], 'the name stays for the day the member is gone');
            self::assertSame('http://old.example/2025/note/annotations/abc', $comment['permalink'], 'the rest of the comment is as it was');
        }
        foreach (['r1', 'w1', 'g1', 'b1', 'c1', 'l1', 'p1'] as $key) {
            self::assertSame($document['annotations']['reply']['http://old.example/2025/note/annotations/' . $key], $replies['http://old.example/2025/note/annotations/' . $key], $key . ' is left as it was');
        }
        $unresolved = array_map(static fn (array $row): string => $row['value'], $converted->unresolved);
        sort($unresolved);
        self::assertSame(['http://old.example/profile/bo', 'http://old.example/profile/gone', 'http://old.example/profile/late', 'http://old.example/profile/shut'], $unresolved, 'a made-here author on the site\'s own host who is no one member (gone, two with that handle, closed, or made after the comment) is listed; a remote one or a webmention is not');
        self::assertFalse(DocumentReferences::convert($converted->document, $map, $addresses)->changed, 'converting again changes nothing');
    }

    // Catches: a member's WebSub secrets left under the followed member's public id after the upgrade, so that the secret is not found and a delivery is no
    // longer checked against its signature; and a secret ever being treated as a reference (looked up or listed).
    public function testAWebSubSecretIsKeptForTheMemberItWasMadeForAndNeverListed(): void
    {
        $member = DocumentReferences::convert([
            'entity_subtype' => 'Idno\Entities\User',
            'pubsub_secrets' => [self::BO_URL => 'bo-secret-0123', 'https://example.test/profile/gone' => 'gone-secret-4567', 7 => self::ADA_URL],
        ], $this->map());

        self::assertSame([self::BO => 'bo-secret-0123', 'https://example.test/profile/gone' => 'gone-secret-4567', 7 => self::ADA_URL], $member->document['pubsub_secrets'], 'the keys of members are ids, every value is what it was, in the same order');
        self::assertSame([['field' => 'pubsub_secrets', 'value' => 'https://example.test/profile/gone']], $member->unresolved, 'only the key of a member that is gone is listed: never a secret');
        self::assertNotContains(self::ADA_URL, DocumentReferences::valuesIn(['entity_subtype' => 'Idno\Entities\User', 'pubsub_secrets' => [7 => self::ADA_URL]]), 'a value is not looked up');
        self::assertFalse(DocumentReferences::convert($member->document, $this->map())->changed);
    }

    // Catches: the administrator who banned a member (stored on the member by 1.9) being named by public id after the upgrade, when the ban is read by id.
    public function testTheAdministratorWhoBannedAMemberIsNamedByIdAndADeletedOneIsNotListed(): void
    {
        $banned = DocumentReferences::convert(['entity_subtype' => 'Idno\Entities\User', 'banned' => 1_700_000_000, 'ban_reason' => 'spam', 'banned_by' => self::ADA_URL], $this->map());
        self::assertSame(self::ADA, $banned->document['banned_by']);
        self::assertSame(['entity_subtype' => 'Idno\Entities\User', 'banned' => 1_700_000_000, 'ban_reason' => 'spam', 'banned_by' => self::ADA], $banned->document);

        $gone = DocumentReferences::convert(['entity_subtype' => 'Idno\Entities\User', 'banned_by' => 'https://example.test/profile/deleted-admin'], $this->map());
        self::assertSame('https://example.test/profile/deleted-admin', $gone->document['banned_by']);
        self::assertSame([], $gone->unresolved, 'an administrator who has since been deleted is the expected state');
    }

    // Catches: an upgraded portfolio listing nothing (its posts were named by public id and are found by record id), losing the order of its posts, or the upgrade
    // listing as a failure a post that was deleted since (the expected state).
    public function testAPortfolioNamesItsPostsByIdInTheOrderTheyWereIn(): void
    {
        $first = 'https://example.test/2023/first';
        $second = 'https://example.test/2023/second';
        $gone = 'https://example.test/2023/deleted';
        $map = ReferenceMap::of([
            self::ADA_URL => ['id' => self::ADA, 'type' => 'user'],
            $first => ['id' => 'f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1', 'type' => 'entity'],
            $second => ['id' => 's2s2s2s2s2s2s2s2s2s2s2s2s2s2s2s2', 'type' => 'entity'],
        ]);
        $portfolio = ['entity_subtype' => 'IdnoPlugins\\Portfolios\\Portfolio', 'owner' => self::ADA_URL, 'access' => 'PUBLIC', 'items' => [$second, $gone, $first], 'portfolio_slug' => 'best'];

        $converted = DocumentReferences::convert($portfolio, $map);

        self::assertSame(['s2s2s2s2s2s2s2s2s2s2s2s2s2s2s2s2', $gone, 'f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1'], $converted->document['items']);
        self::assertSame([self::ADA, 'best'], [$converted->document['owner'], $converted->document['portfolio_slug']]);
        self::assertSame([], $converted->unresolved, 'a post deleted since is the expected state');
        self::assertFalse(DocumentReferences::convert($converted->document, $map)->changed, 'converting a converted portfolio changes nothing');
    }

    private const CASE = 'IdnoPlugins\\Moderation\\Entities\\ModerationCase';

    /**
     * Catches: an upgraded moderation case that no longer names its comment, loses the key a new report of the same comment is matched by, forgets which reporters
     * were already told (they are mailed again), or a note's author staying a public id.
     */
    public function testAModerationCaseOfAComment1Dot9IsRebuiltFromTheIds(): void
    {
        $post = 'https://example.test/view/' . self::CLUB;
        $comment = 'https://example.test/2025/note/annotations/abc-123';
        $members = MemberDirectory::of([
            ['id' => self::ADA, 'handle' => 'ada', 'created' => 1000, 'uuid' => self::ADA_URL],
            ['id' => self::BO, 'handle' => 'bo', 'created' => 1000, 'uuid' => self::BO_URL],
        ]);
        $map = ReferenceMap::of([
            $post => ['id' => self::CLUB, 'type' => 'entity'],
            self::ADA_URL => ['id' => self::ADA, 'type' => 'user'],
            self::BO_URL => ['id' => self::BO, 'type' => 'user'],
        ], $members);
        $case = [
            'entity_subtype' => self::CASE,
            'owner' => 'https://example.test/moderation',
            'access' => 'MODERATION',
            'target_type' => 'comment',
            'target_uuid' => $post,
            'target_local' => $comment,
            'target_key' => sha1("comment\n" . $post . "\n" . $comment),
            'subject_uuid' => self::BO_URL,
            'resolved_by' => self::ADA_URL,
            'notes' => [['time' => 5, 'by' => self::ADA_URL, 'by_name' => 'Ada', 'text' => 'Seen.'], ['time' => 6, 'by' => 'https://example.test/view/gone', 'text' => 'Old.']],
            'kept_comment' => ['subtype' => 'reply', 'local' => $comment, 'annotation' => ['permalink' => $comment, 'owner_url' => 'https://example.test/profile/bo', 'content' => 'Hi']],
            'reviewed_mailed' => [sha1(self::ADA_URL) => 'action', sha1('https://example.test/view/gone') => 'none'],
        ];
        $addresses = new SiteAddresses('https://example.test/', []);

        $converted = DocumentReferences::convert($case, $map, $addresses);

        $document = $converted->document;
        self::assertSame(self::CLUB, $document['target_uuid']);
        self::assertSame('abc-123', $document['target_local'], 'the comment is named by its id');
        self::assertSame(sha1("comment\n" . self::CLUB . "\nabc-123"), $document['target_key']);
        self::assertSame([self::BO, self::ADA], [$document['subject_uuid'], $document['resolved_by']]);
        self::assertSame([self::ADA, 'https://example.test/view/gone'], array_column($document['notes'], 'by'), 'a note of a member who is gone is left');
        self::assertSame('Seen.', $document['notes'][0]['text']);
        self::assertSame($comment, $document['kept_comment']['local'], 'the key the comment was stored under stays, so a restore keeps it counted as made here');
        self::assertSame(self::BO, $document['kept_comment']['annotation']['owner_id'] ?? null, 'the removed comment names its author by id');
        self::assertSame([sha1(self::ADA) => 'action', sha1('https://example.test/view/gone') => 'none'], $document['reviewed_mailed']);
        self::assertSame(['https://example.test/moderation', 'MODERATION'], [$document['owner'], $document['access']], 'the owner and audience of a record that belongs to the site are no references');
        self::assertSame([], $converted->unresolved, 'a deleted member is no failure');

        $again = DocumentReferences::convert($document, $map, $addresses);
        self::assertFalse($again->changed, 'converting a converted case changes nothing');
    }
}
