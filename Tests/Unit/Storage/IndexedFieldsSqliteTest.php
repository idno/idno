<?php

declare(strict_types=1);

namespace Tests\Unit\Storage;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Idno\Storage\Platform\Dialect;
use Idno\Storage\Platform\SqliteConnectionSetup;
use Idno\Storage\Platform\SqliteDialect;
use Idno\Storage\SchemaMigrator;
use Tests\Storage\Contract\IndexedFieldsContract;
use Tests\Storage\Fixtures\IndexedFields\FieldRecord;
use Tests\Storage\Fixtures\IndexedFields\UniqueRecord;
use Tests\Storage\StatementRecorder;

/**
 * Declared indexed fields on SQLite: a new in-memory database per test, set up as the site's
 * connections are, with the schema migrations run. Needs nothing but PHP: the unit tier.
 *
 * An indexed field is an index on an expression (`idno_<collection>_ix_<field>`, COLLATE NOCASE);
 * SQLite indexes the whole value, so it reports no prefix length.
 */
final class IndexedFieldsSqliteTest extends IndexedFieldsContract
{
    /** A new in-memory database with the site's connection setup, the recorder among its middlewares and the schema migrations run. */
    protected function newConnection(StatementRecorder $recorder): Connection
    {
        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            (new Configuration())->setMiddlewares([new SqliteConnectionSetup(), $recorder]),
        );
        (new SchemaMigrator($connection))->migrate();

        return $connection;
    }

    /** Close the connection, which ends the in-memory database. */
    protected function dropConnection(Connection $connection): void
    {
        $connection->close();
    }

    /** The SQLite dialect on the connection. */
    protected function newDialect(Connection $connection): Dialect
    {
        return new SqliteDialect($connection);
    }

    /** The length SQLite reports for an index declared with this length: null, as it indexes the whole value. */
    protected function expectedLength(int $declared): ?int
    {
        return null;
    }

    public function testTheIndexIsAnExpressionIndexThatQueriesUse(): void
    {
        $this->indexes->reconcile(FieldRecord::class, UniqueRecord::class);
        $this->saveAll(['a' => ['f' => 'x', 'code' => 'c'], 'b' => ['f' => 'y']]);

        $indexes = $this->connection->fetchAllKeyValue("select name, sql from sqlite_master where type = 'index' and name like 'idno_entities_ix_%' order by name");
        self::assertSame(['idno_entities_ix_access', 'idno_entities_ix_code', 'idno_entities_ix_f'], array_keys($indexes));
        self::assertStringStartsWith('CREATE UNIQUE INDEX', strtoupper((string) $indexes['idno_entities_ix_code']));
        self::assertStringContainsString('collate nocase', strtolower((string) $indexes['idno_entities_ix_f']));
        self::assertStringNotContainsString('idno_ci', (string) $indexes['idno_entities_ix_f'], 'built-in collations only');

        foreach ([new \Idno\Storage\Criterion\Equals('f', 'X'), new \Idno\Storage\Criterion\In('f', ['x', 'y'])] as $criterion) {
            self::assertNotSame([], $this->ids($criterion));
            $statement = $this->recorder->last('/^select t\./');
            $plan = implode("\n", array_column($this->connection->fetchAllAssociative('explain query plan ' . $statement['sql'], $statement['params']), 'detail'));
            self::assertStringContainsString('USING INDEX idno_entities_ix_f', $plan, $statement['sql']);
        }
    }

    /**
     * SQLite enforces no lengths (as for `_id` and `uuid`): an access value longer than the 255
     * characters of MySQL's column is stored, and found by the whole value.
     */
    public function testAnAccessValueOfAnyLengthIsStored(): void
    {
        $long = str_repeat('x', 300);
        $this->saveAll(['long' => ['access' => $long]]);

        self::assertSame(['long'], $this->ids(['access' => $long]));
        self::assertSame([], $this->ids(['access' => str_repeat('x', 255)]));
    }

    public function testAQueryOnAccessUsesTheSchemasIndex(): void
    {
        $this->saveAll(['a' => ['access' => 'PUBLIC', 'entity_subtype' => 'status'], 'b' => ['access' => 'SITE', 'entity_subtype' => 'status']]);

        self::assertSame(1, $this->store->count('entities', self::criteria(['entity_subtype' => ['$in' => ['status', 'article']], 'access' => ['$in' => ['PUBLIC']]])));
        $statement = $this->recorder->last('/^select count/');
        $plan = implode("\n", array_column($this->connection->fetchAllAssociative('explain query plan ' . $statement['sql'], $statement['params']), 'detail'));
        self::assertStringContainsString('INDEX idno_entities_ix_access', $plan, $statement['sql']);

        // The index is on the very expression queries compare (SQLite uses it only then): the
        // migration writes it out, the dialect builds it.
        $index = (string) $this->connection->fetchOne("select sql from sqlite_master where type = 'index' and name = 'idno_entities_ix_access'");
        self::assertStringContainsString(str_replace('t."data"', '"data"', $this->dialect->indexedFieldValue('t', 'access')) . ' COLLATE NOCASE', $index);
    }
}
