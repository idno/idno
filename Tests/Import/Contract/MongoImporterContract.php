<?php

declare(strict_types=1);

namespace Tests\Import\Contract;

use Doctrine\DBAL\Connection;
use Idno\Storage\Files\FileStore;
use Idno\Storage\SchemaCatalog;
use Idno\Storage\SchemaMigrator;
use Idno\Storage\SettingsRecordStore;
use Idno\Upgrade\Mongo\ImportedReferences;
use Idno\Upgrade\Mongo\MongoDocument;
use Idno\Upgrade\Mongo\MongoImporter;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Storage\PrivateDatabase;
use Tests\Unit\Upgrade\Mongo\ArrayMongoSource;

/**
 * The MongoDB importer's behaviour, whatever the target database: a binding gives it an empty target
 * (target()) and says where the database differs (equatedUuids(), tooDeep()). The source is an
 * ArrayMongoSource and the file store a FileStore on the in-memory Flysystem adapter.
 *
 * Bound to an SQLite file in a temporary directory in the unit tier (Tests/Unit/Upgrade/Mongo/
 * MongoImporterTest) and to a private MySQL or MariaDB database of the rig's server
 * (Tests/Import/MongoImporterMySqlTest).
 */
abstract class MongoImporterContract extends TestCase
{
    protected const HOST = 'example.com';

    protected ?Connection $connection = null;

    protected ?FileStore $files = null;

    /**
     * A connection to a new, empty database (no table at all), removed by dropTarget().
     */
    abstract protected function target(): Connection;

    /**
     * Drops the target database a test used.
     *
     * @param Connection $connection The connection that target() returned
     */
    abstract protected function dropTarget(Connection $connection): void;

    /**
     * Pairs of uuids that differ in their bytes and that the database's collation equates.
     *
     * @return list<array{0: string, 1: string}> The pairs of uuids, each pair equal for the collation and different in bytes
     */
    abstract protected function equatedUuids(): array;

    /**
     * A nesting depth (of objects and arrays, the document itself the first) that the target refuses
     * a document at (or that has no JSON form at all).
     */
    abstract protected function tooDeep(): int;

    /**
     * Opens a new empty target and an in-memory file store.
     */
    protected function setUp(): void
    {
        $this->connection = $this->target();
        $this->files = new FileStore(new Filesystem(new InMemoryFilesystemAdapter()), self::HOST);
    }

    /**
     * Drops the target database.
     */
    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->dropTarget($this->connection);
            $this->connection = null;
        }
    }

    // ------------------------------------------------------------------ the cases

    public function testEveryDocumentIsImportedOrARejectAndCountsAddUp(): void
    {
        $source = $this->site()
            ->add('entities', ['_id' => self::id(9), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'no uuid'])
            ->addUnreadable('entities', self::id(10), 'a value of type MongoDB\\BSON\\Binary cannot be imported', '{"_id":{"$oid":"' . self::id(10) . '"}}');

        $result = $this->import($source);

        $this->assertSame(['source' => 5, 'imported' => 3, 'rejected' => 2], $result['collections']['entities']);
        $this->assertSame(['source' => 1, 'imported' => 1, 'rejected' => 0], $result['collections']['reader']);
        $this->assertSame(['source' => 1, 'imported' => 1, 'rejected' => 0], $result['collections']['site']);
        $this->assertSame(['source' => 1, 'imported' => 1, 'rejected' => 0], $result['collections']['config']);
        foreach ($result['collections'] as $collection => $counts) {
            $this->assertSame($counts['source'], $counts['imported'] + $counts['rejected'], $collection);
        }
        $this->assertSame(3, $this->rows('idno_entities'));
        $this->assertSame(1, $this->rows('idno_reader'));
        $this->assertSame(1, $this->rows('idno_site'));
        $this->assertSame(2, $this->rejectCount('entities'));
        $this->assertSame(0, $this->rejectCount('config'));
    }

    public function testAnImportedRecordReadsBackAsTheSourceDocument(): void
    {
        $source = (new ArrayMongoSource())->add('entities', [
            '_id' => self::id(1),
            'uuid' => 'http://example.com/view/' . self::id(1),
            'owner' => 'http://example.com/view/' . self::id(2),
            'entity_subtype' => 'IdnoPlugins\\Status\\Status',
            'odd%2Efield%24name' => 'escaped',
            'annotations' => ['like' => ['http://example%2Ecom/1' => ['content' => 'liked', 'time' => 1700000000]]],
            'created' => 1700000000,
        ]);

        $this->import($source);

        $store = PrivateDatabase::recordStore($this->connection);
        $this->assertSame([
            '_id' => self::id(1),
            'uuid' => 'http://example.com/view/' . self::id(1),
            'owner' => 'http://example.com/view/' . self::id(2),
            'entity_subtype' => 'IdnoPlugins\\Status\\Status',
            'annotations' => ['like' => ['http://example.com/1' => ['content' => 'liked', 'time' => 1700000000]]],
            'created' => 1700000000,
            'odd.field$name' => 'escaped',
            'siteid' => null,
        ], $store->findById('entities', self::id(1)));
        $this->assertSame('status', $this->connection->fetchOne('select type from idno_entities where id = ?', [self::id(1)]), 'the type column holds the alias of entity_subtype');
    }

    public function testADocumentWithoutAUuidIsARejectWithItsJson(): void
    {
        $document = ['_id' => self::id(3), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'no uuid'];
        $this->import((new ArrayMongoSource())->add('entities', $document));

        $this->assertSame([[
            'collection' => 'entities',
            'legacy_uuid' => '',
            'legacy_id' => self::id(3),
            'reason' => 'the document has no uuid',
            'contents' => json_encode($document),
        ]], $this->rejects());
        $this->assertSame(0, $this->rows('idno_entities'));
    }

    public function testADocumentWithAnUnsupportedValueIsARejectWithItsReason(): void
    {
        $json = '{"_id":{"$oid":"' . self::id(4) . '"},"blob":{"$binary":{"base64":"AA==","subType":"00"}}}';
        $this->import((new ArrayMongoSource())->addUnreadable('entities', self::id(4), 'a value of type MongoDB\\BSON\\Binary cannot be imported', $json));

        $rejects = $this->rejects();
        $this->assertCount(1, $rejects);
        $this->assertSame('a value of type MongoDB\\BSON\\Binary cannot be imported', $rejects[0]['reason']);
        $this->assertSame($json, $rejects[0]['contents']);
        $this->assertSame(self::id(4), $rejects[0]['legacy_id']);
    }

    public function testASecondDocumentWithTheSameUuidIsTheReject(): void
    {
        $uuid = 'http://example.com/view/shared';
        $source = (new ArrayMongoSource())
            ->add('entities', ['_id' => self::id(6), 'uuid' => $uuid, 'body' => 'second'])
            ->add('entities', ['_id' => self::id(5), 'uuid' => $uuid, 'body' => 'first']);

        $result = $this->import($source);

        $this->assertSame(['source' => 2, 'imported' => 1, 'rejected' => 1], $result['collections']['entities']);
        $this->assertSame('first', PrivateDatabase::recordStore($this->connection)->findByUuid('entities', $uuid)['body'] ?? null, 'the one with the smaller _id is kept');
        $rejects = $this->rejects();
        $this->assertSame(self::id(6), $rejects[0]['legacy_id']);
        $this->assertSame($uuid, $rejects[0]['legacy_uuid']);
        $this->assertStringContainsString('same uuid', $rejects[0]['reason']);
    }

    public function testUuidsTheDatabaseEquatesAreOneRecord(): void
    {
        $source = new ArrayMongoSource();
        $n = 20;
        foreach ($this->equatedUuids() as [$first, $second]) {
            $source->add('entities', ['_id' => self::id($n++), 'uuid' => $first]);
            $source->add('entities', ['_id' => self::id($n++), 'uuid' => $second]);
        }

        $result = $this->import($source);

        $pairs = count($this->equatedUuids());
        $this->assertSame(['source' => 2 * $pairs, 'imported' => $pairs, 'rejected' => $pairs], $result['collections']['entities']);
        foreach ($this->rejects() as $reject) {
            $this->assertStringContainsString('same uuid', $reject['reason']);
        }
    }

    public function testAFourByteCharacterIsImported(): void
    {
        $document = ['_id' => self::id(7), 'uuid' => 'http://example.com/view/emoji', 'body' => 'Moving house 🏠 with 𝄞', 'title' => '😀'];
        $this->import((new ArrayMongoSource())->add('entities', $document));

        $this->assertSame('Moving house 🏠 with 𝄞', PrivateDatabase::recordStore($this->connection)->findById('entities', self::id(7))['body'] ?? null);
    }

    public function testADocumentNestedDeeperThanTheServerAcceptsIsARejectNotACrash(): void
    {
        $deep = 'bottom';
        for ($i = 1; $i < $this->tooDeep(); ++$i) {
            $deep = ['level' => $deep];
        }
        $source = (new ArrayMongoSource())
            ->add('entities', ['_id' => self::id(8), 'uuid' => 'http://example.com/view/deep', 'deep' => $deep])
            ->add('entities', ['_id' => self::id(9), 'uuid' => 'http://example.com/view/shallow', 'body' => 'fine']);

        $result = $this->import($source);

        $this->assertSame(['source' => 2, 'imported' => 1, 'rejected' => 1], $result['collections']['entities']);
        $this->assertSame(self::id(8), $this->rejects()[0]['legacy_id']);
    }

    public function testTheConfigurationBecomesTheSettings(): void
    {
        $config = ['_id' => self::id(11), 'title' => 'My site', 'plugins' => ['Status', 'Text'], 'odd%2Ekey' => true, 'site_secret' => 'secret'];
        $this->import((new ArrayMongoSource())->add('config', $config));

        $this->assertSame(
            // (with the plugin that serves a 1.x plugin's own pages on: an imported site whose plugins' pages were not found after the import would be a bug)
            ['_id' => self::id(11), 'title' => 'My site', 'plugins' => ['Status', 'Text', 'LegacyPages'], 'site_secret' => 'secret', 'odd.key' => true],
            PrivateDatabase::recordStore($this->connection)->findLatest(SettingsRecordStore::COLLECTION),
        );
        $this->assertSame([], $this->rejects());
    }

    /**
     * A MongoDB site that had chosen its home page content has the HomepageTypes plugin on the stored list of plugins after the import, with its choice
     * kept. Catches: an imported site whose home page suddenly lists every content type.
     */
    public function testASiteThatHadChosenItsHomePageContentHasThePluginOnItsList(): void
    {
        $this->import((new ArrayMongoSource())->add('config', ['_id' => self::id(11), 'title' => 'My site', 'plugins' => ['Status', 'Text'], 'default_feed_content' => ['photos', 'posts']]));

        $settings = PrivateDatabase::recordStore($this->connection)->findLatest(SettingsRecordStore::COLLECTION);

        $this->assertSame(['Status', 'Text', 'HomepageTypes', 'LegacyPages'], $settings['plugins'] ?? null);
        $this->assertSame(['photos', 'posts'], $settings['default_feed_content'] ?? null);
    }

    public function testAnOlderConfigurationDocumentIsARejectSuperseded(): void
    {
        $source = (new ArrayMongoSource())
            ->add('config', ['_id' => self::id(13), 'title' => 'Older', 'created' => 100])
            ->add('config', ['_id' => self::id(12), 'title' => 'Newer', 'created' => 200])
            ->add('config', ['_id' => self::id(14), 'title' => 'No date']);

        $result = $this->import($source);

        $this->assertSame(['source' => 3, 'imported' => 1, 'rejected' => 2], $result['collections']['config']);
        $this->assertSame('Newer', PrivateDatabase::recordStore($this->connection)->findLatest('config')['title'] ?? null);
        $rejects = $this->rejects();
        $this->assertEqualsCanonicalizing([self::id(13), self::id(14)], array_column($rejects, 'legacy_id'));
        $this->assertSame([MongoImporter::SUPERSEDED, MongoImporter::SUPERSEDED], array_column($rejects, 'reason'));
    }

    public function testTheConfigurationTheSourceNamesWinsWhateverItsId(): void
    {
        foreach ([self::id(15), self::id(16)] as $named) {
            $this->dropTarget($this->connection);
            $this->connection = $this->target();
            $source = (new ArrayMongoSource())
                ->add('config', ['_id' => self::id(15), 'title' => 'Fifteen', 'created' => 100])
                ->add('config', ['_id' => self::id(16), 'title' => 'Sixteen', 'created' => 200])
                ->loadConfiguration($named);

            $result = $this->import($source);

            $this->assertSame(['source' => 2, 'imported' => 1, 'rejected' => 1], $result['collections']['config']);
            $this->assertSame($named, PrivateDatabase::recordStore($this->connection)->findLatest('config')['_id'] ?? null);
            $this->assertSame([MongoImporter::SUPERSEDED], array_column($this->rejects(), 'reason'));
            $this->assertNotContains($named, array_column($this->rejects(), 'legacy_id'));
        }
    }

    /**
     * Configurations the import cannot use, each as a way to add it to a source and what the error message names.
     *
     * @return array<string, array{0: \Closure(ArrayMongoSource): ArrayMongoSource, 1: string}> The cases, by what is wrong with the configuration
     */
    public static function unusableConfigurations(): array
    {
        return [
            'a key the settings table refuses' => [static fn (ArrayMongoSource $source): ArrayMongoSource => $source->add('config', ['_id' => self::id(17), 'title ' => 'ends in a space']), 'cannot end in a space'],
            'no plain form' => [static fn (ArrayMongoSource $source): ArrayMongoSource => $source->addUnreadable('config', self::id(17), 'a value of type MongoDB\\BSON\\Binary cannot be imported', '{}'), 'MongoDB\\BSON\\Binary'],
        ];
    }

    /**
     * A configuration the site ran with that cannot become the settings stops the import and names it, and nothing is marked complete.
     *
     * @dataProvider unusableConfigurations
     *
     * @param \Closure(ArrayMongoSource): ArrayMongoSource $add Adds the unusable configuration to the source
     */
    public function testAConfigurationTheSiteRanWithThatCannotBeTheSettingsStopsTheImport(\Closure $add, string $why): void
    {
        $source = $add((new ArrayMongoSource())->add('config', ['_id' => self::id(18), 'title' => 'A usable but superseded one']))->loadConfiguration(self::id(17));

        try {
            $this->import($source);
            $this->fail('Another configuration was taken in its place.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(self::id(17), $e->getMessage());
            $this->assertStringContainsString($why, $e->getMessage());
        }
        $this->assertSame([self::newestMigration()], (new SchemaMigrator($this->connection))->pending(), 'nothing is marked complete');
        $this->assertSame(0, $this->rows('idno_settings'));
    }

    public function testFilesAreStoredUnderTheirOwnIdsWithTheirMetadata(): void
    {
        $id = self::id(30);
        $source = (new ArrayMongoSource())->addFile(
            ['_id' => $id, 'length' => 11, 'chunkSize' => 261120, 'uploadDate' => '1700000000123', 'filename' => 'pixel.png', 'metadata' => ['filename' => 'pixel.png', 'mime_type' => 'image/png', 'attached_entity' => 'http://example.com/view/1']],
            'hello world',
        );

        $result = $this->import($source);

        $this->assertSame(['source' => 1, 'copied' => 1, 'skipped' => 0, 'bytes' => 11], $result['files']);
        $this->assertSame(self::HOST . '/' . $id[0] . '/' . $id[1] . '/' . $id[2] . '/' . $id[3] . '/' . $id . '.file', $this->files->path($id));
        $stored = $this->files->find($id);
        $this->assertNotNull($stored);
        $this->assertSame(
            ['filename' => 'pixel.png', 'mime_type' => 'image/png', 'attached_entity' => 'http://example.com/view/1', 'length' => 11, 'chunkSize' => 261120, 'uploadDate' => '1700000000123'],
            $stored->metadata,
        );
        $this->assertSame('hello world', stream_get_contents($this->files->readStream($id)));
    }

    public function testAFileWithTopLevelMetadataKeepsItsMimeType(): void
    {
        $id = self::id(31);
        $source = (new ArrayMongoSource())->addFile(['_id' => $id, 'length' => 3, 'filename' => '/var/uploads/old.txt', 'mime_type' => 'text/plain'], 'old');

        $this->import($source);

        $this->assertSame(['length' => 3, 'filename' => 'old.txt', 'mime_type' => 'text/plain'], $this->files->find($id)?->metadata);
    }

    /**
     * Whether the file in GridFS has an md5 recorded.
     *
     * @return array<string, array{0: bool}> The two cases
     */
    public static function withAndWithoutMd5(): array
    {
        return ['GridFS recorded an md5' => [true], 'GridFS recorded none' => [false]];
    }

    /**
     * A file already in the store with the same length (and md5, when GridFS recorded one) is skipped, not copied again.
     *
     * @dataProvider withAndWithoutMd5
     */
    public function testAFileAlreadyThereWithTheSameLengthIsSkipped(bool $md5): void
    {
        $id = self::id(32);
        $file = ['_id' => $id, 'length' => 5, 'filename' => 'a.txt', 'metadata' => ['mime_type' => 'text/plain']] + ($md5 ? ['md5' => md5('bytes')] : []);
        $this->files->storeAs($id, self::stream('bytes'), MongoDocument::fileMetadata($file));

        $result = $this->import((new ArrayMongoSource())->addFile($file, 'bytes'));

        $this->assertSame(['source' => 1, 'copied' => 0, 'skipped' => 1, 'bytes' => 0], $result['files']);
    }

    /**
     * Files whose recorded length or md5 does not match their bytes, each with the text the error must hold.
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}> The cases, by what is wrong
     */
    public static function wrongFiles(): array
    {
        return [
            'a length GridFS does not hold' => [['length' => 10], 'bytes were read from GridFS'],
            'an md5 the bytes do not have' => [['length' => 5, 'md5' => md5('other')], 'md5'],
        ];
    }

    /**
     * A file with a wrong length or md5 stops the import, names the file, and leaves no copy of it.
     *
     * @dataProvider wrongFiles
     *
     * @param array<string, mixed> $fields The GridFS file fields that are wrong
     */
    public function testAWrongSizeOrMd5StopsTheImport(array $fields, string $message): void
    {
        $source = (new ArrayMongoSource())->addFile(['_id' => self::id(33), 'filename' => 'a.txt'] + $fields, 'bytes');

        try {
            $this->import($source);
            $this->fail('The import went on.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(self::id(33), $e->getMessage());
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertNull($this->files->find(self::id(33)), 'nothing of a file that did not copy correctly is left');
        $this->assertNotSame([], (new SchemaMigrator($this->connection))->pending(), 'a stopped import leaves the newest migration pending');
    }

    public function testATargetThatIsNotEmptyIsRefusedAndUntouched(): void
    {
        // A migrated database.
        (new SchemaMigrator($this->connection))->migrate();
        $this->connection->executeStatement("insert into idno_settings (name, value, position) values ('title', '\"Kept\"', 0)");
        $before = $this->snapshot();
        $this->assertRefused();
        $this->assertSame($before, $this->snapshot());

        // A database holding any other table.
        $this->dropTarget($this->connection);
        $this->connection = $this->target();
        $this->connection->executeStatement('create table other_application (x int)');
        $before = $this->snapshot();
        $this->assertRefused();
        $this->assertSame($before, $this->snapshot());
    }

    public function testTheNewestMigrationIsRecordedLast(): void
    {
        $newest = self::newestMigration();
        $failing = $this->site(failBeforeLastFile: true)
            ->addFile(['_id' => self::id(35), 'length' => 1, 'filename' => 'a'], 'a')
            ->addFile(['_id' => self::id(36), 'length' => 1, 'filename' => 'b'], 'b');
        try {
            $this->import($failing);
            $this->fail('The source did not fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('The source failed before its last file.', $e->getMessage());
        }
        $this->assertSame([$newest], (new SchemaMigrator($this->connection))->pending(), 'everything else ran; the newest is left');

        $this->dropTarget($this->connection);
        $this->connection = $this->target();
        $this->import($this->site()->addFile(['_id' => self::id(35), 'length' => 1, 'filename' => 'a'], 'a'));
        $this->assertSame([], (new SchemaMigrator($this->connection))->pending());
    }

    public function testOtherCollectionsAreNamedAndNotImported(): void
    {
        $source = $this->site()
            ->add('sessions', ['_id' => self::id(40), 'data' => 'x'])
            ->add('activitypub_inbox', ['_id' => self::id(41), 'uuid' => 'http://example.com/inbox/1'])
            ->addFile(['_id' => self::id(42), 'length' => 1, 'filename' => 'a'], 'a');

        $result = $this->import($source);

        $this->assertSame(['activitypub_inbox', 'sessions'], $result['notImported']);
        $this->assertFalse((new SchemaCatalog($this->connection))->hasTable('idno_activitypub_inbox'));
        $this->assertSame(0, $this->rows('idno_sessions'));
        $this->assertSame(0, $this->rejectCount('sessions') + $this->rejectCount('activitypub_inbox'));
    }

    public function testASourceWrittenToDuringTheImportStopsIt(): void
    {
        $source = $this->site()->claimCount('entities', 7);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('still being written to');
        $this->import($source);
    }

    /**
     * Catches: an imported site whose posts, groups, follows and files still name each other by public address: they would break the day the site stops
     * reading addresses, and a private photo is only closed when its file names the post's id.
     */
    public function testEveryReferenceBetweenImportedRecordsIsStoredAsARecordId(): void
    {
        $this->import($this->referenceSite());

        $store = PrivateDatabase::recordStore($this->connection);
        $alice = $store->findById('entities', self::id(1));
        $this->assertSame([self::id(2) => ['name' => 'Bob'], self::uuid(90) => ['name' => 'Gone']], $alice['following'], 'a follow by id, and the one of nobody left under its address');
        $this->assertArrayNotHasKey('pubsub_pending', $alice, 'a wait for a hub expires in a day');
        $this->assertSame([self::id(1), self::id(3)], $store->findById('entities', self::id(2))['following'], 'the 2014 list of people as values holds their ids, which the site reads as follows of both');
        $group = $store->findById('entities', self::id(4));
        $this->assertSame([self::id(1), self::id(2)], $group['read']);
        $this->assertSame(self::id(1), $group['owner']);
        $post = $store->findById('entities', self::id(5));
        $this->assertSame(self::id(1), $post['owner']);
        $this->assertSame(self::id(4), $post['access'], 'the audience is the group');
        $this->assertSame(['created' => 1700000010, 'updated' => 1700000011], ['created' => $post['created'], 'updated' => $post['updated']], 'the pass changes no time');
        $this->assertSame(self::id(1), $this->connection->fetchOne('select owner from idno_entities where id = ?', [self::id(5)]), 'the owner column follows');
        $like = $store->findById('entities', self::id(7));
        $this->assertSame(self::id(5), $like['object_context_id']);
        $this->assertArrayNotHasKey('object_context_uuid', $like);
        $invitation = $store->findById('entities', self::id(8));
        $this->assertSame(self::id(1), $invitation['invited_by']);
        $follower = $store->findById('entities', self::id(9));
        $this->assertSame(self::id(2), $follower['user_id']);
        $this->assertArrayNotHasKey('user_uuid', $follower);
        $settings = $store->findLatest('config');
        $this->assertSame([self::id(3)], $settings['closed_account_ids'], 'the closed account is known by id');
        $this->assertSame([self::uuid(3), self::uuid(91)], $settings['closed_accounts'], 'the list the site rebuilds from is kept');
        foreach ([60, 61] as $n) {
            $stored = $this->files->find(self::id($n));
            $this->assertSame(self::id(6), $stored?->metadata['attached_entity_id'] ?? null, 'file ' . $n . ' names the post by id');
            $this->assertSame(self::uuid(6), $stored?->metadata['attached_entity'] ?? null, 'and keeps the address, for the way back');
        }
    }

    /**
     * Catches: an account that was closed (its deletion still running) on Idno 1.9 coming back to life: its posts readable by everyone again after the import,
     * because the set of closed accounts is read from the mark records and the member's own closing time, which the import did not look at.
     */
    public function testAccountsClosedOnRelease19AreStillClosedAfterTheImport(): void
    {
        $mark = static fn (int $n, string $account): array => ['_id' => self::id($n), 'uuid' => self::uuid($n), 'entity_subtype' => 'Idno\\Entities\\ClosedAccount', 'account_uuid' => $account, 'owner' => 'http://example.com/accounts', 'access' => 'ACCOUNT_RECORD', 'publish_status' => 'published', 'slug' => 'account-record-' . $n, 'created' => 1700000100 + $n, 'updated' => 1700000100 + $n];
        $member = static fn (int $n, string $handle, array $more = []): array => ['_id' => self::id($n), 'uuid' => self::uuid($n), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => $handle, 'owner' => false, 'access' => 'PUBLIC', 'created' => 1700000000 + $n, 'updated' => 1700000000 + $n] + $more;
        $source = (new ArrayMongoSource())
            ->add('entities', $member(1, 'alice'))
            ->add('entities', $member(2, 'carol', ['account_closed' => 1700000500, 'account_removing_until' => 1700000800, 'account_removing_by' => 'a-claim']))
            ->add('entities', $member(3, 'erin', ['account_closed' => 1700000501]))
            ->add('entities', $member(4, 'frank'))
            ->add('entities', $mark(10, self::uuid(2)))
            ->add('entities', $mark(11, self::uuid(4)))
            ->add('entities', $mark(12, self::uuid(95)))
            ->add('entities', ['_id' => self::id(20), 'uuid' => self::uuid(20), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'a closed account\'s post', 'owner' => self::uuid(2), 'access' => 'PUBLIC', 'created' => 1700000900, 'updated' => 1700000900])
            ->add('config', ['_id' => self::id(99), 'title' => 'Example']);

        $this->import($source);

        $store = PrivateDatabase::recordStore($this->connection);
        $settings = $store->findLatest('config');
        $this->assertEqualsCanonicalizing([self::id(2), self::id(3), self::id(4)], $settings['closed_account_ids'] ?? [], 'the member whose deletion was running, the one closed with no mark and the one marked without a closing time');
        $this->assertEqualsCanonicalizing([self::uuid(2), self::uuid(3), self::uuid(4)], $settings['closed_accounts'] ?? [], 'the public ids stay beside them: the site rebuilds the set from them when an account is closed or opened');
        $this->assertSame(self::id(2), $store->findById('entities', self::id(20))['owner']);
        $this->assertSame($mark(10, self::uuid(2)) + ['siteid' => null], $store->findById('entities', self::id(10)), 'the marks are left exactly as they were');
        $this->assertSame($mark(12, self::uuid(95)) + ['siteid' => null], $store->findById('entities', self::id(12)), 'also the one that names no member');
        $listed = array_map(static fn (array $row): array => [$row['record_id'], $row['field'], $row['value']], $this->connection->fetchAllAssociative('select record_id, field, value from idno_upgrade_unresolved order by n'));
        $this->assertSame([[self::id(12), 'account_uuid', self::uuid(95)]], $listed, 'a mark that names no member is listed, and the marks hold nothing else the pass lists');
    }

    /**
     * Catches: an imported reference that matches nothing being guessed at (a capital, a slash, a missing record) or dropped: the owner would change silently.
     */
    public function testAReferenceThatMatchesNoRecordIsLeftExactlyAsItWasAndListed(): void
    {
        $odd = [
            'owner' => strtoupper(self::uuid(1)),
            'access' => self::uuid(2) . '/',
        ];
        $source = (new ArrayMongoSource())
            ->add('entities', ['_id' => self::id(1), 'uuid' => self::uuid(1), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => 'alice', 'owner' => false])
            ->add('entities', ['_id' => self::id(2), 'uuid' => self::uuid(2), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => 'bob', 'owner' => false])
            ->add('entities', ['_id' => self::id(3), 'uuid' => self::uuid(3), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'a'] + $odd)
            ->add('entities', ['_id' => self::id(4), 'uuid' => self::uuid(4), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'b', 'owner' => self::uuid(92), 'access' => "http://example.com/view/x\nINJECTED"])
            ->add('entities', ['_id' => self::id(5), 'uuid' => self::uuid(5), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'c', 'owner' => self::uuid(1), 'access' => 'PUBLIC']);

        $this->import($source);

        $store = PrivateDatabase::recordStore($this->connection);
        $a = $store->findById('entities', self::id(3));
        $this->assertSame([$odd['owner'], $odd['access']], [$a['owner'], $a['access']], 'left exactly as it was');
        $b = $store->findById('entities', self::id(4));
        $this->assertSame([self::uuid(92), "http://example.com/view/x\nINJECTED"], [$b['owner'], $b['access']]);
        $this->assertSame(self::id(1), $store->findById('entities', self::id(5))['owner'], 'the exact address beside them is converted');
        $listed = array_map(static fn (array $row): array => [$row['record_id'], $row['field'], $row['value']], $this->connection->fetchAllAssociative('select record_id, field, value from idno_upgrade_unresolved order by n'));
        $this->assertEqualsCanonicalizing([
            [self::id(3), 'owner', $odd['owner']],
            [self::id(3), 'access', $odd['access']],
            [self::id(4), 'owner', self::uuid(92)],
            [self::id(4), 'access', "http://example.com/view/x\nINJECTED"],
        ], $listed);
    }

    /**
     * Catches: an imported member's comments no longer recognised as theirs (cannot edit or delete them), or a remote page's claim of a member's address made theirs.
     */
    public function testAnImportedMadeHereCommentIsStoredWithItsMembersId(): void
    {
        $key = 'http://old.example/2023/a-note/annotations/' . md5('x');
        $mention = 'http://old.example/2023/a-note/annotations/' . md5('y');
        $comment = static fn (string $permalink, string $content): array => ['permalink' => $permalink, 'owner_name' => 'Bob', 'owner_url' => 'http://old.example/profile/bob', 'owner_image' => 'http://old.example/file/p/me.png', 'content' => $content, 'time' => 1700000020, 'title' => ''];
        $source = (new ArrayMongoSource())
            ->add('entities', ['_id' => self::id(1), 'uuid' => self::uuid(1), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => 'alice', 'owner' => false, 'created' => 1700000000])
            ->add('entities', ['_id' => self::id(2), 'uuid' => self::uuid(2), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => 'bob', 'owner' => false, 'created' => 1700000000])
            ->add('entities', ['_id' => self::id(3), 'uuid' => self::uuid(3), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'a', 'owner' => self::uuid(1), 'access' => 'PUBLIC', 'annotations' => ['reply' => [
                $key => $comment($key, 'Bob wrote this'),
                $mention => $comment('http://remote.example/r/1', 'A page that names Bob'),
            ]]]);

        $known = new \Idno\Upgrade\References\KnownAddresses(new \Idno\Config\BootConfig(['url' => 'http://example.com/', 'previous_addresses' => ['http://old.example/']], false));
        (new MongoImporter($source, $this->connection, $this->files, new NullLogger(), null, $known))->run(static function (string $line): void {
        });

        $replies = PrivateDatabase::recordStore($this->connection)->findById('entities', self::id(3))['annotations']['reply'];
        $own = $replies[$key];
        $this->assertSame(self::id(2), $own['owner_id']);
        $this->assertArrayNotHasKey('owner_url', $own);
        $this->assertArrayNotHasKey('owner_image', $own);
        $this->assertArrayNotHasKey('owner_id', $replies[$mention], 'a page that names a member is not that member');
        $this->assertSame('http://old.example/profile/bob', $replies[$mention]['owner_url']);
    }

    /**
     * Catches: an import that has to be started again from nothing when the reference pass is run twice: the pass must find everything converted and write nothing.
     */
    public function testRunningTheReferencePassAgainWritesNothing(): void
    {
        $source = $this->referenceSite();
        $this->import($source);
        $store = PrivateDatabase::recordStore($this->connection);
        $before = [$this->connection->fetchAllAssociative('select id, data from idno_entities order by id'), $this->connection->fetchAllAssociative('select name, value from idno_settings order by name'), $this->connection->fetchOne('select count(*) from idno_upgrade_unresolved')];
        $metadata = $this->files->find(self::id(60))?->metadata;

        $tally = (new ImportedReferences($source, $store, $this->connection, PrivateDatabase::dialect($this->connection), $this->files))->run(static function (string $line): void {
        });

        $this->assertSame(0, $tally->writes());
        $this->assertSame($before, [$this->connection->fetchAllAssociative('select id, data from idno_entities order by id'), $this->connection->fetchAllAssociative('select name, value from idno_settings order by name'), $this->connection->fetchOne('select count(*) from idno_upgrade_unresolved')]);
        $this->assertSame($metadata, $this->files->find(self::id(60))?->metadata);
    }

    /**
     * Catches: a stored reference the pass forgot (one in no list of fields): it would stop working when records are known by id only.
     */
    public function testNoStoredDocumentHoldsThePublicIdOfARecordUnlessItIsOnPurpose(): void
    {
        $this->import($this->referenceSite());

        $public = array_flip($this->connection->fetchFirstColumn('select uuid from idno_entities'));
        $onPurpose = ['uuid' => true, 'closed_accounts' => true];
        $left = [];
        $walk = static function (mixed $value, string $where) use (&$walk, $public, &$left): void {
            if (is_string($value) && isset($public[$value])) {
                $left[] = $where;
            } elseif (is_array($value)) {
                foreach ($value as $key => $each) {
                    if (is_string($key) && isset($public[$key])) {
                        $left[] = $where . ' (a key)';
                    }
                    $walk($each, $where . '.' . $key);
                }
            }
        };
        $checked = 0;
        foreach ($this->connection->fetchAllAssociative('select id, data from idno_entities') as $row) {
            foreach (json_decode((string) $row['data'], true) as $field => $value) {
                if (!isset($onPurpose[$field])) {
                    $walk($value, $row['id'] . ' ' . $field);
                }
            }
            ++$checked;
        }
        foreach ($this->connection->fetchAllKeyValue('select name, value from idno_settings') as $name => $value) {
            if (!isset($onPurpose[$name])) {
                $walk(json_decode((string) $value, true), 'the setting ' . $name);
            }
        }
        // what is listed is what is left: the follow of nobody (its address is no record's)
        $this->assertSame([], $left);
        $this->assertGreaterThanOrEqual(10, $checked);
    }

    /**
     * Catches: an imported site that cannot find its files once its address changes: nothing in its settings says which folder they are in, and a setting it
     * already has is overwritten.
     */
    public function testTheFilesFolderIsStoredAsTheSettingWhenTheConfigurationNamesNone(): void
    {
        $file = ['_id' => self::id(35), 'length' => 1, 'filename' => 'a'];
        $this->import($this->site()->addFile($file, 'a'), static fn (): string => 'files.example');
        $this->assertSame('files.example', PrivateDatabase::recordStore($this->connection)->findLatest('config')['file_path_host'] ?? null);

        $this->dropTarget($this->connection);
        $this->connection = $this->target();
        $this->files = new FileStore(new Filesystem(new InMemoryFilesystemAdapter()), self::HOST);
        $named = (new ArrayMongoSource())->add('config', ['_id' => self::id(6), 'title' => 'Example', 'file_path_host' => 'named.example'])->addFile($file, 'a');
        $this->import($named, static fn (): string => 'files.example');
        $this->assertSame('named.example', PrivateDatabase::recordStore($this->connection)->findLatest('config')['file_path_host'] ?? null);

        $this->dropTarget($this->connection);
        $this->connection = $this->target();
        $this->import($this->site(), static fn (): ?string => null);
        $this->assertArrayNotHasKey('file_path_host', PrivateDatabase::recordStore($this->connection)->findLatest('config') ?? [], 'no files were used: nothing to name');
    }

    /**
     * Catches: a second import (after a failed one, or into a new database) stopping on the first file the earlier run marked with its post, or copying it again.
     *
     * @dataProvider withAndWithoutMd5
     */
    public function testAnImportRunTwiceOverMarkedFilesEndsAsOneRun(bool $md5): void
    {
        $file = ['_id' => self::id(60), 'length' => 1, 'filename' => 'a.png', 'metadata' => ['mime_type' => 'image/png']] + ($md5 ? ['md5' => md5('a')] : []);
        $source = $this->site()
            ->add('entities', ['_id' => self::id(8), 'uuid' => self::uuid(8), 'entity_subtype' => 'IdnoPlugins\\Photo\\Photo', 'owner' => self::uuid(1), 'created' => 1700000008, 'attachments' => [['_id' => self::id(60)]]])
            ->addFile($file, 'a');
        $this->import($source);
        $first = $this->files->find(self::id(60))?->metadata;
        $this->assertSame(self::id(8), $first['attached_entity_id'] ?? null, 'the first run marked the file');

        $this->dropTarget($this->connection);
        $this->connection = $this->target();
        $result = $this->import($source);

        $this->assertSame(['source' => 1, 'copied' => 0, 'skipped' => 1, 'bytes' => 0], $result['files'], 'the file is there already');
        $this->assertSame($first, $this->files->find(self::id(60))?->metadata, 'and ends marked as after one run');
        $this->assertSame(1, $result['references']['filesMarked'], 'the second run marked it afresh');
    }

    /**
     * Catches: a repeat import stopping on a file whose source metadata carries an empty `attached_entity` (the pass writes the post's address over it, as it does
     * for a file with none).
     */
    public function testARepeatImportOverAFileWithAnEmptyAttachmentMarkEndsAsOneRun(): void
    {
        $file = ['_id' => self::id(60), 'length' => 1, 'filename' => 'a.png', 'metadata' => ['mime_type' => 'image/png', 'attached_entity' => '']];
        $source = $this->site()
            ->add('entities', ['_id' => self::id(8), 'uuid' => self::uuid(8), 'entity_subtype' => 'IdnoPlugins\\Photo\\Photo', 'owner' => self::uuid(1), 'created' => 1700000008, 'attachments' => [['_id' => self::id(60)]]])
            ->addFile($file, 'a');
        $this->import($source);
        $first = $this->files->find(self::id(60))?->metadata;
        $this->assertSame(self::uuid(8), $first['attached_entity'] ?? null, 'the pass named the post where the source had an empty mark');

        $this->dropTarget($this->connection);
        $this->connection = $this->target();
        $result = $this->import($source);

        $this->assertSame(1, $result['files']['skipped']);
        $this->assertSame($first, $this->files->find(self::id(60))?->metadata);
    }

    /**
     * Catches: a site that imported before (its posts attach files kept on local disk, none in GridFS, no folder named) ending incomplete after everything else
     * was imported; and a site WITH GridFS files and no folder being told only after its records were imported.
     */
    public function testPostsThatAttachFilesWithNoGridFsFilesAndNoFolderAreCountedMissing(): void
    {
        $this->files = new FileStore(new Filesystem(new InMemoryFilesystemAdapter()), static function (): string {
            throw new \RuntimeException('No folder can be named.');
        });
        $source = $this->site()->add('entities', ['_id' => self::id(8), 'uuid' => self::uuid(8), 'entity_subtype' => 'IdnoPlugins\\Photo\\Photo', 'owner' => self::uuid(1), 'created' => 1700000008, 'attachments' => [['_id' => self::id(60)]]]);

        $result = $this->import($source);

        $this->assertSame(1, $result['references']['filesMissing']);
        $this->assertSame(self::id(1), PrivateDatabase::recordStore($this->connection)->findById('entities', self::id(8))['owner'], 'the references were converted all the same');
        $this->assertSame([], (new SchemaMigrator($this->connection))->pending());
    }

    public function testAFolderThatCannotBeNamedStopsAnImportThatHasFilesBeforeAnyRecordIsImported(): void
    {
        $this->files = new FileStore(new Filesystem(new InMemoryFilesystemAdapter()), static function (): string {
            throw new \RuntimeException('No folder can be named.');
        });

        try {
            $this->import($this->site()->addFile(['_id' => self::id(60), 'length' => 1, 'filename' => 'a'], 'a'));
            $this->fail('The import went on.');
        } catch (\RuntimeException $e) {
            $this->assertSame('No folder can be named.', $e->getMessage());
        }
        $this->assertSame(0, $this->rows('idno_entities'), 'no record was imported');
    }

    /**
     * Catches: a record with no `created` getting a new creation time (its column) from the pass that converts its references.
     */
    public function testTheReferencePassKeepsTheCreatedColumnOfARecordThatHasNoCreatedTime(): void
    {
        $source = $this->site()->add('entities', ['_id' => self::id(8), 'uuid' => self::uuid(8), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'no time', 'owner' => self::uuid(1)]);
        $this->import($source);
        $store = PrivateDatabase::recordStore($this->connection);
        // as the first pass saved it, with its owner still an address and a creation time of long ago
        $record = $store->findById('entities', self::id(8));
        $record['owner'] = self::uuid(1);
        $store->save('entities', $record);
        $this->connection->executeStatement("update idno_entities set created = '1000' where id = ?", [self::id(8)]);

        (new ImportedReferences($source, $store, $this->connection, PrivateDatabase::dialect($this->connection), $this->files))->run(static function (string $line): void {
        });

        $this->assertSame(self::id(1), $store->findById('entities', self::id(8))['owner'], 'it was converted');
        $this->assertSame('1000', (string) $this->connection->fetchOne('select created from idno_entities where id = ?', [self::id(8)]));
        $this->assertArrayNotHasKey('created', $store->findById('entities', self::id(8)));
    }

    /**
     * Catches: a file two posts attach being given to the second post, or the second claim passing unseen.
     */
    public function testAFileTwoPostsAttachBelongsToTheFirstAndTheSecondIsListed(): void
    {
        $this->import($this->referenceSite());

        $this->assertSame(self::id(6), $this->files->find(self::id(60))?->metadata['attached_entity_id'] ?? null);
        $this->assertSame(
            [[self::id(10), 'attachments', self::id(60)]],
            array_map(static fn (array $row): array => [$row['record_id'], $row['field'], $row['value']], $this->connection->fetchAllAssociative("select record_id, field, value from idno_upgrade_unresolved where field = 'attachments'")),
        );
    }

    // ------------------------------------------------------------------ helpers

    /**
     * A small site: three entities, a feed item, the site record and the configuration.
     */
    protected function site(bool $failBeforeLastFile = false): ArrayMongoSource
    {
        return (new ArrayMongoSource($failBeforeLastFile))
            ->add('entities', ['_id' => self::id(1), 'uuid' => 'http://example.com/view/' . self::id(1), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => 'alice', 'owner' => false, 'created' => 1700000000])
            ->add('entities', ['_id' => self::id(2), 'uuid' => 'http://example.com/view/' . self::id(2), 'entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'Hello', 'owner' => 'http://example.com/view/' . self::id(1), 'created' => 1700000001])
            ->add('entities', ['_id' => self::id(3), 'uuid' => 'http://example.com/view/' . self::id(3), 'entity_subtype' => 'IdnoPlugins\\Text\\Entry', 'title' => 'An article', 'owner' => 'http://example.com/view/' . self::id(1), 'created' => 1700000002])
            ->add('reader', ['_id' => self::id(4), 'uuid' => 'http://example.com/reader/1', 'entity_subtype' => 'Idno\\Entities\\Reader\\FeedItem'])
            ->add('site', ['_id' => self::id(5), 'uuid' => 'http://example.com/view/' . self::id(5), 'entity_subtype' => 'Idno\\Core\\Site', 'domain' => 'example.com'])
            ->add('config', ['_id' => self::id(6), 'title' => 'Example']);
    }

    /**
     * A site whose records name each other by public address, as a 1.x site did: members (one followed, one gone), a group, a post for the group, a photo with
     * two files (and a third that is not in GridFS), a like, and a configuration that closes an account.
     */
    protected function referenceSite(): ArrayMongoSource
    {
        $user = static fn (int $n, string $handle, array $more = []): array => ['_id' => self::id($n), 'uuid' => self::uuid($n), 'entity_subtype' => 'Idno\\Entities\\User', 'handle' => $handle, 'owner' => false, 'access' => 'PUBLIC', 'created' => 1700000000 + $n, 'updated' => 1700000000 + $n] + $more;
        $post = static fn (int $n, array $more): array => ['_id' => self::id($n), 'uuid' => self::uuid($n), 'created' => 1700000000 + $n, 'updated' => 1700000001 + $n] + $more;

        return (new ArrayMongoSource())
            ->add('entities', $user(1, 'alice', ['following' => [self::uuid(2) => ['name' => 'Bob'], self::uuid(90) => ['name' => 'Gone']], 'pubsub_pending' => 'a:0:{}']))
            ->add('entities', $user(2, 'bob', ['following' => [self::uuid(1), self::uuid(3)]]))
            ->add('entities', $user(3, 'carol'))
            ->add('entities', $post(4, ['entity_subtype' => 'Idno\\Entities\\AccessGroup', 'title' => 'The team', 'read' => [self::uuid(1), self::uuid(2)], 'write' => [], 'admin' => [self::uuid(1)], 'owner' => self::uuid(1), 'access' => 'SITE']))
            ->add('entities', ['created' => 1700000010, 'updated' => 1700000011] + $post(5, ['entity_subtype' => 'IdnoPlugins\\Status\\Status', 'body' => 'For the team', 'owner' => self::uuid(1), 'access' => self::uuid(4)]))
            ->add('entities', $post(6, ['entity_subtype' => 'IdnoPlugins\\Photo\\Photo', 'body' => 'A photo', 'owner' => self::uuid(2), 'access' => 'SITE', 'attachments' => [['_id' => self::id(60)], ['_id' => self::id(62)]], 'thumbs_small' => [['id' => self::id(61)]]]))
            ->add('entities', $post(7, ['entity_subtype' => 'IdnoPlugins\\Like\\Like', 'object_context_uuid' => self::uuid(5), 'owner' => self::uuid(2)]))
            ->add('entities', $post(8, ['entity_subtype' => 'Idno\\Entities\\Invitation', 'invited_by' => self::uuid(1), 'email' => 'new@example.com', 'owner' => self::uuid(1)]))
            ->add('entities', $post(9, ['entity_subtype' => 'IdnoPlugins\\ActivityPub\\Entities\\ActivityPubFollower', 'user_uuid' => self::uuid(2), 'actor' => 'https://remote.example/users/a', 'owner' => self::uuid(2)]))
            ->add('entities', $post(10, ['entity_subtype' => 'IdnoPlugins\\Photo\\Photo', 'body' => 'The same file again', 'owner' => self::uuid(2), 'access' => 'SITE', 'attachments' => [['_id' => self::id(60)]]]))
            ->addFile(['_id' => self::id(60), 'length' => 1, 'filename' => 'a.png', 'metadata' => ['mime_type' => 'image/png']], 'a')
            ->addFile(['_id' => self::id(61), 'length' => 1, 'filename' => 'b.png', 'metadata' => ['mime_type' => 'image/png']], 'b')
            ->add('config', ['_id' => self::id(99), 'title' => 'Example', 'closed_accounts' => [self::uuid(3), self::uuid(91)]]);
    }

    /**
     * The public address of the record with the id ending in the number, as the 1.x site stored it.
     *
     * @param int $n The number the id ends in
     */
    protected static function uuid(int $n): string
    {
        return 'http://example.com/view/' . self::id($n);
    }

    /**
     * Runs the import of a source into the target and reports what it did.
     *
     * @return array{collections: array<string, array{source: int, imported: int, rejected: int}>, files: array{source: int, copied: int, skipped: int, bytes: int}, notImported: list<string>} The counts per collection, the files copied or skipped, and what was not imported
     */
    protected function import(ArrayMongoSource $source, ?\Closure $filesFolder = null): array
    {
        $this->assertNotNull($this->connection);
        $this->assertNotNull($this->files);

        return (new MongoImporter($source, $this->connection, $this->files, new NullLogger(), $filesFolder))->run(static function (string $line): void {
        });
    }

    /**
     * A 24-hex-digit id ending in $n.
     */
    protected static function id(int $n): string
    {
        return sprintf('6aff2dc3a96cd4f9%08x', $n);
    }

    /**
     * A temporary in-memory stream holding the bytes, positioned at the start.
     *
     * @return resource The stream, open for reading
     */
    protected static function stream(string $bytes)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /**
     * The version name of the newest schema migration the code ships.
     */
    protected static function newestMigration(): string
    {
        $versions = array_map(
            static fn (string $file): string => substr(basename($file, '.php'), strlen('Version')),
            glob(dirname(__DIR__, 3) . '/Idno/Storage/Migrations/Version*.php') ?: [],
        );
        sort($versions);

        return (string) end($versions);
    }

    /**
     * The number of rows in a table of the target.
     *
     * @param string $table The name of the table
     */
    protected function rows(string $table): int
    {
        return (int) $this->connection?->fetchOne('select count(*) from ' . $table);
    }

    /**
     * The number of rows the import rejected from a collection.
     *
     * @param string $collection The name of the source collection
     */
    protected function rejectCount(string $collection): int
    {
        return (int) $this->connection?->fetchOne('select count(*) from idno_upgrade_rejects where collection = ?', [$collection]);
    }

    /**
     * The rows the import rejected, in the order it rejected them.
     *
     * @return list<array{collection: string, legacy_uuid: string, legacy_id: string, reason: string, contents: string}> One entry per rejected row, with the reason
     */
    protected function rejects(): array
    {
        return array_map(
            static fn (array $row): array => array_map('strval', $row),
            $this->connection?->fetchAllAssociative('select collection, legacy_uuid, legacy_id, reason, contents from idno_upgrade_rejects order by n') ?? [],
        );
    }

    /**
     * Every table of the target with its rows.
     *
     * @return array<string, list<array<string, mixed>>> The rows of each table, by table name
     */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach ((new SchemaCatalog($this->connection))->tables() as $table) {
            $snapshot[$table] = $this->connection->fetchAllAssociative('select * from ' . $table);
        }

        return $snapshot;
    }

    /**
     * Checks that an import into a target that is not empty is refused, and that no file was written.
     */
    private function assertRefused(): void
    {
        try {
            $this->import($this->site()->addFile(['_id' => self::id(34), 'length' => 1, 'filename' => 'a'], 'a'));
            $this->fail('A target that is not empty was written to.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('new, empty database', $e->getMessage());
        }
        $this->assertNull($this->files?->find(self::id(34)), 'no file was written');
    }
}
