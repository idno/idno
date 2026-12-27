<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Core\Logging;
use Idno\Legacy\LegacyExtensions;
use Idno\Storage\ConnectionParameters;
use Idno\Storage\IndexedFields;
use Idno\Storage\SchemaCatalog;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Tests\Storage\PrivateDatabase;

/**
 * Enabling a plugin in the admin page creates the indexes its entity classes declare, through the
 * container's IndexedFields: the adapter's `reconcilePluginIndexes()` is called directly, with the
 * fixture classes' directories as the plugin's directory. The indexes are made in private databases,
 * never on the site's tables. A failure is logged and answered false (the page shows the message:
 * `ExtensionsControllerTest`).
 */
final class PluginIndexedFieldsTest extends TestCase
{
    private string $logFile;

    private string|false $previousErrorLog;

    private int $previousLevel;

    /** Skips unless the database is SQL, then sends the log to a file of its own at warning level and clears the session's messages. */
    protected function setUp(): void
    {
        parent::setUp();
        $family = ConnectionParameters::driverFamily(Idno::container()->get(BootConfig::class)->all());
        if (!in_array($family, ['mysql', 'sqlite'], true)) {
            self::markTestSkipped('The site\'s database is not SQL: it has no indexed fields, and the page skips them.');
        }
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'idno-log-');
        $this->previousErrorLog = ini_get('error_log');
        ini_set('error_log', $this->logFile);
        $this->previousLevel = Idno::site()->logging()->loglevel_filter;
        Idno::site()->logging()->setLogLevel(Logging::LEVEL_WARNING);
        Idno::site()->session()->flushMessages();
    }

    /** Puts back the log file, the log level and the session's messages. */
    protected function tearDown(): void
    {
        if (isset($this->logFile)) {
            Idno::site()->logging()->setLogLevel($this->previousLevel);
            ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
            @unlink($this->logFile);
            Idno::site()->session()->flushMessages();
        }
        parent::tearDown();
    }

    /**
     * Creates the indexes the plugin's entity classes in the directory declare; true when it worked and false when it failed (the failure is logged).
     */
    private static function reconcile(string $plugin, string $directory): bool
    {
        return (new LegacyExtensions())->reconcilePluginIndexes($plugin, $directory);
    }

    /**
     * On a site with the schema (the rig's, since the switch: its tables are made by idno:upgrade),
     * enabling a plugin creates the indexes its entity classes declare. The page is given an
     * IndexedFields on a private database with the schema migrations run, so that the site's own
     * tables are never changed.
     */
    public function testEnablingAPluginOnASiteWithTheSchemaCreatesItsIndexes(): void
    {
        $site = new SchemaCatalog(Idno::container()->get('database_connection'));
        self::assertTrue($site->hasTable('idno_entities'), 'the site has the schema');
        $siteIndexes = $site->indexedFields('entities');
        $private = PrivateDatabase::sqliteMemory();
        $catalog = new SchemaCatalog($private);
        self::assertSame(['access'], $catalog->indexedFields('entities'), 'only the schema\'s own index');

        try {
            self::withContainer(
                [IndexedFields::class => static fn (): IndexedFields => new IndexedFields($private, PrivateDatabase::dialect($private), $catalog)],
                static fn () => self::reconcile('Fixtures', dirname(__DIR__) . '/Storage/Fixtures/IndexedFields'),
            );

            $catalog->forget();
            self::assertSame([], array_values(array_diff(['actor_id', 'code', 'f'], $catalog->indexedFields('entities'))), 'the plugin\'s indexes exist');
            self::assertContains('child_field', $catalog->indexedFields('reader'));
            $site->forget();
            self::assertSame($siteIndexes, $site->indexedFields('entities'), 'the site\'s own tables are untouched');
        } finally {
            PrivateDatabase::drop($private);
        }
    }

    /**
     * A site without the tables of the schema (a 1.x site not yet upgraded) gets nothing, and no
     * log line: here an IndexedFields on a private empty database.
     */
    public function testASiteWithoutTheNewTablesGetsNothingAndNoMessage(): void
    {
        $private = PrivateDatabase::sqliteMemory(migrate: false);
        $catalog = new SchemaCatalog($private);

        try {
            self::withContainer(
                [IndexedFields::class => static fn (): IndexedFields => new IndexedFields($private, PrivateDatabase::dialect($private), $catalog)],
                static fn () => self::reconcile('Fixtures', dirname(__DIR__) . '/Storage/Fixtures/IndexedFields'),
            );

            $catalog->forget();
            self::assertSame([], $catalog->tables());
            self::assertSame('', (string) file_get_contents($this->logFile));
        } finally {
            PrivateDatabase::drop($private);
        }
    }

    /** Catches: a plugin whose declared indexes cannot be created being enabled in silence, or the failure stopping it from being enabled. */
    public function testAFailureIsLoggedAndReported(): void
    {
        // The fixture declares an invalid field name: reconcile() throws before any DDL.
        self::assertFalse(self::reconcile('Broken', dirname(__DIR__) . '/Storage/Fixtures/IndexedFieldsInvalid'));

        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('Could not create the indexes of plugin Broken: InvalidArgumentException', $log);
    }

    /**
     * Runs $test with Idno::container() replaced by one that delegates to the site's container,
     * except for the services $overrides gives (a closure that throws, or returns the service).
     *
     * @param array<string, \Closure(): mixed> $overrides What replaces a service, by service id: a closure that throws or returns the service.
     * @param \Closure $test The code to run while the container is replaced.
     */
    private static function withContainer(array $overrides, \Closure $test): void
    {
        $original = Idno::container();
        $container = new class ($original, $overrides) implements ContainerInterface {
            /**
             * A container that answers from its overrides first and from the inner container otherwise.
             *
             * @param array<string, \Closure(): mixed> $overrides What replaces a service, by service id.
             */
            public function __construct(private readonly ContainerInterface $inner, private readonly array $overrides)
            {
            }

            /** The service of the id: the override when there is one, otherwise the site's own. */
            public function get(string $id): mixed
            {
                return isset($this->overrides[$id]) ? ($this->overrides[$id])() : $this->inner->get($id);
            }

            /** Whether the id is an override or a service of the site's container. */
            public function has(string $id): bool
            {
                return isset($this->overrides[$id]) || $this->inner->has($id);
            }
        };
        Idno::setContainer($container);
        try {
            $test();
        } finally {
            Idno::setContainer($original);
        }
    }

    public function testAMissingServiceIsLoggedAndReported(): void
    {
        $answer = null;
        self::withContainer(
            [IndexedFields::class => static fn () => throw new ServiceNotFoundException(IndexedFields::class)],
            static function () use (&$answer): void {
                $answer = self::reconcile('Missing', dirname(__DIR__) . '/Storage/Fixtures/IndexedFields');
            },
        );

        self::assertFalse($answer);
        self::assertStringContainsString('Could not create the indexes of plugin Missing: ' . ServiceNotFoundException::class, (string) file_get_contents($this->logFile));
    }

    public function testASiteWhoseDatabaseIsNotSqlIsSkippedSilently(): void
    {
        $answer = null;
        self::withContainer(
            [
                BootConfig::class => static fn (): BootConfig => new BootConfig(['database' => \Tests\Unit\Storage\PluginBackendFixture::class], false),
                IndexedFields::class => static fn () => throw new \RuntimeException('IndexedFields was fetched on a site whose database is not SQL'),
            ],
            static function () use (&$answer): void {
                $answer = self::reconcile('Fixtures', dirname(__DIR__) . '/Storage/Fixtures/IndexedFields');
            },
        );

        self::assertTrue($answer, 'a site with no indexed fields has nothing to fail');
        self::assertSame('', (string) file_get_contents($this->logFile));
    }
}
