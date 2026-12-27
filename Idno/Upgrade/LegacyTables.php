<?php

declare(strict_types=1);

namespace Idno\Upgrade;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Idno\Config\BootConfig;
use Idno\Storage\ConnectionParameters;
use Idno\Storage\Platform\Dialect;
use Idno\Storage\SchemaCatalog;
use Idno\Storage\SettingsRecordStore;
use Idno\Upgrade\References\ReferenceConverter;
use Idno\Upgrade\References\UnresolvedReferences;

/**
 * What the upgrade of a 1.x database left behind, for the site's admin (the page
 * `/admin/legacytables` and `idno:upgrade --drop-legacy`):
 *
 *  - the legacy tables: the 1.x tables the upgrade renamed `legacy_<name>` (each name of
 *    LegacyDataCopier::LEGACY_TABLES), kept until the admin deletes them; names() reads them from
 *    the SchemaCatalog (the request's one catalog statement, already read by the schema gate),
 *    present() adds each one's APPROXIMATE row count (the engine's estimate, ONE statement on MySQL
 *    and MariaDB: `information_schema.tables.table_rows`; a COUNT(*) each on SQLite, where they do
 *    not occur);
 *  - the rejects: the rows the upgrade could not carry (`idno_upgrade_rejects`), listed by
 *    collection, 1.x uuid and reason (never their contents), and never deleted;
 *  - the unresolved references: the references to other records the upgrade left as they were because they name no record
 *    (`idno_upgrade_unresolved`), counted and listed a bounded number at a time, never deleted;
 *  - the reappeared tables: 1.x tables an old Idno process created again after the upgrade completed
 *    (LegacyDataCopier::reappearedTables()). Nothing reads them; they are listed only, never dropped
 *    here.
 *
 * drop() deletes the legacy tables, and only those: exactly `legacy_` + a name of LEGACY_TABLES,
 * only once the upgrade is complete, and never while the three 1.x `entities` tables are back beside
 * it (LegacyDataCopier::isOneXBesideCompletedUpgrade(), the schema gate's own rule: an undo or a
 * restored backup, where the legacy_ tables may be the only copy of something). The 1.x child tables
 * (`<c>_metadata`, `<c>_search`, whose foreign keys reference `<c>`) are dropped before their parent,
 * one `DROP TABLE IF EXISTS` each, so foreign-key checks stay on; a failure part-way leaves the rest,
 * and drop() again finishes, except when a table outside the fourteen has a foreign key into a
 * legacy table (LegacyTableReferenced): that must be dealt with first.
 *
 * On a site whose database is not SQL (MongoDB, or a plugin's backend class) there is never anything: nothing is fetched (no
 * connection, no catalog), every list is empty, drop() returns 0. Each closure returns the service
 * it names, fetched only when needed.
 */
final class LegacyTables
{
    /** The rejects of the upgrade (RowWriter writes them). */
    public const REJECTS_TABLE = RowWriter::REJECTS;

    /** The unresolved references of the upgrade (UnresolvedReferences writes them). */
    public const UNRESOLVED_TABLE = UnresolvedReferences::TABLE;

    /** The most unresolved references the page and the console list. */
    public const UNRESOLVED_LIMIT = 100;

    /** The most rejects one call to rejects() returns. */
    public const MAX_LIMIT = 1000;

    /** MySQL's and MariaDB's errors for a DROP refused by another table's foreign key. */
    private const FOREIGN_KEY_ERRORS = [1217, 1451, 3730];

    /** @var list<string> the tables the last drop() removed */
    private array $lastDropped = [];

    /**
     * Takes the boot configuration and lazy ways to get the services it asks of, so nothing is built until it is needed.
     *
     * @param \Closure(): Connection       $connection Gives the database connection.
     * @param \Closure(): SchemaCatalog    $catalog    Gives the catalog of the tables that exist.
     * @param \Closure(): LegacyDataCopier $copier     Gives the service that copied the 1.x data.
     * @param \Closure(): Dialect          $dialect    Gives the SQL dialect of the database.
     */
    public function __construct(
        private readonly BootConfig $config,
        private readonly \Closure $connection,
        private readonly \Closure $catalog,
        private readonly \Closure $copier,
        private readonly \Closure $dialect,
    )
    {
    }

    /**
     * Whether the site's database is SQL (MySQL, MariaDB or SQLite): the only kind that can have
     * legacy tables or rejects.
     */
    public function available(): bool
    {
        $family = $this->family();

        return $family === 'mysql' || $family === 'sqlite';
    }

    /**
     * The legacy tables that exist, in the order of LegacyDataCopier::LEGACY_TABLES (`legacy_entities`,
     * ...), from the schema catalog: no statement beyond the catalog's one.
     *
     * @return list<string> The table names (`legacy_...`); empty when the database is not SQL or none exists.
     */
    public function names(): array
    {
        if (!$this->available()) {
            return [];
        }
        $tables = ($this->catalog)()->tables();
        $names = [];
        foreach (LegacyDataCopier::LEGACY_TABLES as $table) {
            if (in_array('legacy_' . $table, $tables, true)) {
                $names[] = 'legacy_' . $table;
            }
        }

        return $names;
    }

    /**
     * The legacy tables that exist, each with an APPROXIMATE row count: on MySQL and MariaDB the
     * engine's estimate (`information_schema.tables.table_rows`, ONE statement for all of them,
     * whatever their size; InnoDB's statistics, which ANALYZE TABLE refreshes), on SQLite a COUNT(*)
     * each (it has no estimate; no 1.x site runs on SQLite). Show them as approximate.
     *
     * @return array<string, int> table name => approximate row count (0 or more)
     */
    public function present(): array
    {
        $names = $this->names();
        if ($names === []) {
            return [];
        }
        $present = array_fill_keys($names, 0);
        if ($this->family() === 'mysql') {
            $rows = ($this->connection)()->fetchAllNumeric(
                'select table_name, table_rows from information_schema.tables where table_schema = database() and table_name in (?)',
                [$names],
                [ArrayParameterType::STRING],
            );
            foreach ($rows as [$table, $count]) {
                $table = strtolower((string) $table);
                if (array_key_exists($table, $present)) {
                    $present[$table] = max(0, (int) $count);
                }
            }

            return $present;
        }
        foreach ($names as $table) {
            $present[$table] = (int) ($this->connection)()->fetchOne('select count(*) from ' . $this->q($table));
        }

        return $present;
    }

    /**
     * A page of the rejects, oldest first: what identifies each row (its collection and 1.x uuid) and
     * why it was not carried, never its contents (they stay in the table).
     *
     * @return list<array{n: int, collection: string, legacy_uuid: string, reason: string}> The rows of the page, oldest first; empty when there is no rejects table.
     */
    public function rejects(int $limit = 100, int $offset = 0): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT || $offset < 0) {
            throw new \InvalidArgumentException(sprintf('A page of rejects has a limit of 1 to %d and an offset of 0 or more.', self::MAX_LIMIT));
        }
        if (!$this->hasRejectsTable()) {
            return [];
        }
        $rows = ($this->connection)()->fetchAllAssociative(
            'select ' . $this->q('n') . ', ' . $this->q('collection') . ', ' . $this->q('legacy_uuid') . ', ' . $this->q('reason')
            . ' from ' . $this->q(self::REJECTS_TABLE) . ' order by ' . $this->q('n') . ' limit ? offset ?',
            [$limit, $offset],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'n' => (int) $row['n'],
            'collection' => (string) $row['collection'],
            'legacy_uuid' => (string) $row['legacy_uuid'],
            'reason' => (string) $row['reason'],
        ], $rows);
    }

    /**
     * How many rows the copy refused so far (0 when nothing has been rejected yet).
     */
    public function rejectCount(): int
    {
        if (!$this->hasRejectsTable()) {
            return 0;
        }

        return (int) ($this->connection)()->fetchOne('select count(*) from ' . $this->q(self::REJECTS_TABLE));
    }

    /**
     * How many references the upgrade left as they were because they name no record.
     */
    public function unresolvedCount(): int
    {
        if (!$this->hasUnresolvedTable()) {
            return 0;
        }

        return (int) ($this->connection)()->fetchOne('select count(*) from ' . $this->q(self::UNRESOLVED_TABLE));
    }

    /**
     * How many files the posts attach are recorded as not converted (the upgrade went on without them on purpose, or the conversion of files did not find
     * them): 0 when nothing is recorded.
     */
    public function unconvertedFiles(): int
    {
        if (!$this->available() || !($this->catalog)()->hasTable(SettingsRecordStore::TABLE)) {
            return 0;
        }
        $value = ($this->connection)()->fetchOne('select ' . $this->q('value') . ' from ' . $this->q(SettingsRecordStore::TABLE) . ' where ' . $this->q('name') . ' = ?', [ReferenceConverter::UNCONVERTED]);
        $count = is_string($value) ? json_decode($value, true) : null;

        return is_int($count) && $count > 0 ? $count : 0;
    }

    /**
     * The first references the upgrade left as they were, oldest first: the collection and record they are in, the field and the value, each safe to print
     * (control characters replaced, a bounded length).
     *
     * @return list<array{collection: string, record_id: string, field: string, value: string}> The references, oldest first; empty when there is no table of them.
     */
    public function unresolved(int $limit = self::UNRESOLVED_LIMIT): array
    {
        if (!$this->hasUnresolvedTable()) {
            return [];
        }

        return (new UnresolvedReferences(($this->connection)()))->first($limit);
    }

    /**
     * The 1.x tables an old Idno process created again after the upgrade completed
     * (LegacyDataCopier::reappearedTables()): MySQL and MariaDB only; asked only when the catalog
     * lists a table of a 1.x name.
     *
     * @return list<string> The names of the tables that are back; empty when none is or the question was not asked.
     */
    public function reappeared(): array
    {
        if ($this->family() !== 'mysql' || array_intersect(LegacyDataCopier::LEGACY_TABLES, ($this->catalog)()->tables()) === []) {
            return [];
        }

        return ($this->copier)()->reappearedTables();
    }

    /**
     * Whether the upgrade of a 1.x database is complete (LegacyDataCopier::completion()): one
     * statement; false when none is on record.
     */
    public function isComplete(): bool
    {
        if (!$this->available() || !($this->catalog)()->hasTable(LegacyDataCopier::PROGRESS_TABLE)) {
            return false;
        }

        return ($this->copier)()->completion() === true;
    }

    /**
     * Whether the three 1.x `entities` tables are back beside a complete upgrade
     * (LegacyDataCopier::isOneXBesideCompletedUpgrade(), the schema gate's rule): then nothing may be
     * deleted. One statement (the completion) when the catalog lists all three, none otherwise.
     */
    public function oneXBesideCompletedUpgrade(): bool
    {
        if (!$this->available()) {
            return false;
        }
        $tables = ($this->catalog)()->tables();
        if (!LegacyDataCopier::isOneXDatabase($tables)) {
            return false;
        }

        return LegacyDataCopier::isOneXBesideCompletedUpgrade($tables, $this->isComplete());
    }

    /**
     * Whether drop() may delete the legacy tables: the upgrade is complete and no 1.x site is back
     * beside it. (Whether there is anything to delete is names().)
     */
    public function deletable(): bool
    {
        return $this->isComplete() && !$this->oneXBesideCompletedUpgrade();
    }

    /**
     * The tables the last drop() removed (each existed when it started), in the order dropped; also
     * after a drop() that failed part-way.
     *
     * @return list<string> The table names; empty before any drop().
     */
    public function lastDropped(): array
    {
        return $this->lastDropped;
    }

    /**
     * Whether there is anything for the admin to see: legacy tables, rejects, unresolved references or reappeared tables.
     * For the admin menu: no statement when legacy tables exist (the catalog says so); otherwise one
     * (a probe of `idno_upgrade_rejects` and `idno_upgrade_unresolved`), and only when the catalog lists a table of a 1.x
     * name, also what reappeared() costs. Nothing on a site whose database is not SQL.
     */
    public function worthShowing(): bool
    {
        if ($this->names() !== []) {
            return true;
        }
        $probed = array_values(array_filter([
            $this->hasRejectsTable() ? self::REJECTS_TABLE : null,
            $this->hasUnresolvedTable() ? self::UNRESOLVED_TABLE : null,
        ]));
        if ($probed !== []) {
            // One statement for both: a site with nothing to show costs the admin menu one probe
            $row = ($this->connection)()->fetchNumeric('select ' . implode(', ', array_map(fn (string $table): string => '(select 1 from ' . $this->q($table) . ' limit 1)', $probed)));
            if ($row !== false && array_filter($row, static fn (mixed $found): bool => $found !== null) !== []) {
                return true;
            }
        }

        return $this->reappeared() !== [];
    }

    /**
     * Deletes the legacy tables (exactly `legacy_` + a name of LegacyDataCopier::LEGACY_TABLES that
     * exists when it starts) and returns how many it removed (lastDropped() names them). The catalog
     * is read afresh first, and forgotten after. The rejects and the upgrade's progress rows are never
     * deleted. With no legacy table there is nothing to do (0). A failure part-way is thrown; the
     * tables not yet dropped stay, and drop() again finishes, except after a LegacyTableReferenced.
     *
     * @throws \LogicException       when the 1.x `entities` tables are back beside the complete upgrade
     *                               (its message is PublicMessage::oneXBesideCompletedUpgrade()), or
     *                               there are legacy tables and the upgrade is not complete; nothing
     *                               is dropped
     * @throws LegacyTableReferenced when another table's foreign key refers to the table being dropped
     */
    public function drop(): int
    {
        $this->lastDropped = [];
        if (!$this->available()) {
            return 0;
        }
        $catalog = ($this->catalog)();
        $catalog->forget();
        if ($this->oneXBesideCompletedUpgrade()) {
            throw new \LogicException(PublicMessage::oneXBesideCompletedUpgrade()->text);
        }
        $names = $this->names();
        if ($names === []) {
            return 0;
        }
        if (!$this->isComplete()) {
            throw new \LogicException('The upgrade of the 1.x database is not complete: its legacy tables are still in use, and none was deleted.');
        }
        try {
            foreach (self::dropOrder($names) as $table) {
                try {
                    ($this->connection)()->executeStatement('drop table if exists ' . $this->q($table));
                } catch (DriverException $e) {
                    if ($e instanceof ForeignKeyConstraintViolationException || in_array($e->getCode(), self::FOREIGN_KEY_ERRORS, true)) {
                        throw new LegacyTableReferenced($table, $this->referencesTo($table), $e);
                    }

                    throw $e;
                }
                $this->lastDropped[] = $table;
            }
        } finally {
            $catalog->forget();
        }

        return count($this->lastDropped);
    }

    /**
     * The tables in an order foreign keys allow: each 1.x collection's `_metadata` and `_search`
     * tables (which reference the collection's table) before every other.
     *
     * @param list<string> $names The table names to drop.
     *
     * @return list<string> The same names, with the `_metadata` and `_search` tables first.
     */
    private static function dropOrder(array $names): array
    {
        $children = array_values(array_filter($names, static fn (string $name): bool => str_ends_with($name, '_metadata') || str_ends_with($name, '_search')));

        return [...$children, ...array_values(array_diff($names, $children))];
    }

    /**
     * `<table>.<constraint>` of each foreign key of another table into $table (MySQL and MariaDB,
     * from information_schema; [] elsewhere, or when it cannot be read).
     *
     * @param string $table The table other tables may reference.
     *
     * @return list<string> The references, each `<table>.<constraint>`; empty when none or unknown.
     */
    private function referencesTo(string $table): array
    {
        if ($this->family() !== 'mysql') {
            return [];
        }
        try {
            $rows = ($this->connection)()->fetchAllNumeric(
                'select table_name, constraint_name from information_schema.referential_constraints where constraint_schema = database() and referenced_table_name = ?',
                [$table],
            );
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): string => $row[0] . '.' . $row[1], $rows);
    }

    /** Whether the table of rows the upgrade rejected exists. */
    private function hasRejectsTable(): bool
    {
        return $this->available() && ($this->catalog)()->hasTable(self::REJECTS_TABLE);
    }

    /** Whether the table of references the upgrade left unresolved exists. */
    private function hasUnresolvedTable(): bool
    {
        return $this->available() && ($this->catalog)()->hasTable(self::UNRESOLVED_TABLE);
    }

    /** Returns the kind of database the site is configured for: `mysql`, `sqlite`, `mongo` or `other`. */
    private function family(): string
    {
        return ConnectionParameters::driverFamily($this->config->all());
    }

    /** Quotes a table or column name for the database's dialect. */
    private function q(string $name): string
    {
        return ($this->dialect)()->quoteIdentifier($name);
    }
}
