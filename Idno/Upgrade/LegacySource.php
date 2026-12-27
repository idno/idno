<?php

declare(strict_types=1);

namespace Idno\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Idno\Storage\Platform\Dialect;

/**
 * The 1.x tables of a database as one step of the upgrade sees them, and every statement that
 * reads them. Nothing here writes to a 1.x table: the only change to them is rename(), which, on a
 * server that refuses it otherwise, first drops the foreign keys of the 1.x tables that it refuses
 * to carry along (no row is touched).
 *
 *  - Built by read(): the database's tables, and the character set and collation of every `uuid`
 *    and `_id` column (one statement each on information_schema).
 *  - Every comparison of a 1.x column with a bound value converts the value to the column's own
 *    character set and collation (`convert(? using <charset>) collate <collation>`), so it is legal
 *    whatever the 1.x table was converted to (utf8mb3 general_ci as shipped; utf8mb4 in any
 *    collation), and a comparison with the `uuid` primary key is a range of that key. No 1.x
 *    column is ever compared with a column of another table: whether a row is accounted for is
 *    decided in PHP, by the exact bytes of its uuid.
 *  - Every read is bounded: a LIMIT on a range of the `uuid` primary key, or a list of primary key
 *    values (`uuid` of a collection table, `_id` of a `_search` table), except count(), which the
 *    copier calls once per collection when it makes its progress row, and configUuids(), whose
 *    LIMIT bounds what it returns but not what the database sorts (the config table holds a handful of
 *    rows).
 *
 * A plain helper of LegacyDataCopier, built with new: not a container service.
 */
final class LegacySource
{
    private const NAME = '/^[a-z0-9_]{1,64}$/';

    /**
     * MySQL 8.4's error for a table whose foreign key refers to a column that is indexed but not
     * unique (`restrict_fk_on_non_standard_key`, on by default there), raised by RENAME TABLE too.
     * MySQL 8.0 and MariaDB never raise it.
     */
    private const FOREIGN_KEY_TO_NON_UNIQUE_KEY = 6125;

    /**
     * Holds what read() found out about the database.
     *
     * @param Connection $connection The connection to the database that holds the 1.x tables
     * @param Dialect $dialect The SQL dialect of that database, which quotes names
     * @param list<string> $tables The names of the tables in the database
     * @param array<string, array<string, array{0: ?string, 1: ?string}>> $columns table => column => [charset, collation]
     */
    private function __construct(
        private readonly Connection $connection,
        private readonly Dialect $dialect,
        private readonly array $tables,
        private readonly array $columns,
    )
    {
    }

    /**
     * Reads the table and column names of the current database (one query for each), so later questions need none.
     */
    public static function read(Connection $connection, Dialect $dialect): self
    {
        $tables = array_map('strval', $connection->fetchFirstColumn('select table_name from information_schema.tables where table_schema = database()'));
        $columns = [];
        foreach ($connection->fetchAllNumeric(
            "select table_name, column_name, character_set_name, collation_name from information_schema.columns where table_schema = database() and column_name in ('uuid', '_id')",
        ) as [$table, $column, $charset, $collation]) {
            $columns[(string) $table][strtolower((string) $column)] = [$charset === null ? null : strtolower((string) $charset), $collation === null ? null : strtolower((string) $collation)];
        }

        return new self($connection, $dialect, $tables, $columns);
    }

    /**
     * The names of the tables in the database.
     *
     * @return list<string> Every table name, as the database has it
     */
    public function tables(): array
    {
        return $this->tables;
    }

    /**
     * Whether the table exists, compared exactly as given.
     */
    public function has(string $table): bool
    {
        return in_array($table, $this->tables, true);
    }

    /**
     * The placeholder of a value compared with $table.$column: converted to the column's character
     * set and collation (a plain `?` for a column without one, a binary string).
     */
    public function param(string $table, string $column): string
    {
        [$charset, $collation] = $this->columns[$table][$column] ?? [null, null];
        if ($charset === null || $collation === null) {
            return '?';
        }
        if (preg_match(self::NAME, $charset) !== 1 || preg_match(self::NAME, $collation) !== 1) {
            throw new \UnexpectedValueException(sprintf('The column %s.%s has a character set or collation this upgrade does not know how to name.', $table, $column));
        }

        return 'convert(? using ' . $charset . ') collate ' . $collation;
    }

    /**
     * The uuid, _id and contents size of the next rows of a collection table after $after (from
     * the first when null), in uuid order.
     *
     * @param string $table The collection table
     * @param string|null $after The uuid to start after; null starts at the first row
     * @param int $limit The most rows to return
     *
     * @return list<array{0: string, 1: string, 2: int}> For each row: the uuid, the `_id` and the contents' size in bytes
     */
    public function nextRows(string $table, ?string $after, int $limit): array
    {
        $rows = [];
        foreach ($this->connection->fetchAllNumeric(
            'select ' . $this->q('uuid') . ', ' . $this->q('_id') . ', length(' . $this->q('contents') . ') from ' . $this->q($table)
            . $this->after($table, $after) . ' order by ' . $this->q('uuid') . ' limit ' . $limit,
            $after === null ? [] : [$after],
        ) as [$uuid, $id, $bytes]) {
            $rows[] = [(string) $uuid, (string) $id, (int) $bytes];
        }

        return $rows;
    }

    /**
     * The uuids of the next rows after $after (from the first when null), in uuid order.
     *
     * @param string $table The collection table
     * @param string|null $after The uuid to start after; null starts at the first row
     * @param int $limit The most uuids to return
     *
     * @return list<string> The uuids, in order
     */
    public function uuidsAfter(string $table, ?string $after, int $limit): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'select ' . $this->q('uuid') . ' from ' . $this->q($table) . $this->after($table, $after) . ' order by ' . $this->q('uuid') . ' limit ' . $limit,
            $after === null ? [] : [$after],
        ));
    }

    /**
     * The uuid, _id and contents size of the rows with these uuids.
     *
     * @param string $table The collection table
     * @param list<string> $uuids The uuids to look up; an empty list gives an empty result
     *
     * @return list<array{0: string, 1: string, 2: int}> For each row found: the uuid, the `_id` and the contents' size in bytes, in uuid order
     */
    public function sizes(string $table, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }
        $rows = [];
        foreach ($this->connection->fetchAllNumeric(
            'select ' . $this->q('uuid') . ', ' . $this->q('_id') . ', length(' . $this->q('contents') . ') from ' . $this->q($table)
            . ' where ' . $this->q('uuid') . ' in (' . $this->params($table, 'uuid', count($uuids)) . ') order by ' . $this->q('uuid'),
            $uuids,
        ) as [$uuid, $id, $bytes]) {
            $rows[] = [(string) $uuid, (string) $id, (int) $bytes];
        }

        return $rows;
    }

    /**
     * The rows with these uuids, in uuid order: uuid, id (the `_id`), entity_subtype, owner,
     * created (the column's Unix time), publish_status, contents.
     *
     * @param string $table The collection table
     * @param list<string> $uuids The uuids to look up; an empty list gives an empty result
     *
     * @return list<array<string, mixed>> The rows found, as the columns named above
     */
    public function rows(string $table, array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            'select ' . $this->q('uuid') . ' as uuid, ' . $this->q('_id') . ' as id, ' . $this->q('entity_subtype') . ' as entity_subtype, '
            . $this->q('owner') . ' as owner, unix_timestamp(' . $this->q('created') . ') as created, ' . $this->q('publish_status') . ' as publish_status, '
            . $this->q('contents') . ' as contents from ' . $this->q($table)
            . ' where ' . $this->q('uuid') . ' in (' . $this->params($table, 'uuid', count($uuids)) . ') order by ' . $this->q('uuid'),
            $uuids,
        );
    }

    /**
     * The size in bytes of the search text of each _id (from the `_search` table; ids without one
     * are left out).
     *
     * @param string $searchTable The `_search` table
     * @param list<string> $ids The `_id`s to look up
     *
     * @return array<string, int> `_id` as asked for => the search text's size in bytes
     */
    public function searchSizes(string $searchTable, array $ids): array
    {
        return array_map('intval', $this->bySearchId($searchTable, $ids, 'length(' . $this->q('search') . ')'));
    }

    /**
     * The search text of each _id (ids without one are left out).
     *
     * @param string $searchTable The `_search` table
     * @param list<string> $ids The `_id`s to look up
     *
     * @return array<string, string> `_id` as asked for => its search text
     */
    public function searchTexts(string $searchTable, array $ids): array
    {
        return array_map('strval', $this->bySearchId($searchTable, $ids, $this->q('search')));
    }

    /**
     * Rows of the config table, newest first (the `created` column, then the greatest uuid), at
     * most $limit.
     *
     * @param string $table The config table
     * @param int $limit The most rows to return
     *
     * @return list<string> The uuids, newest first
     */
    public function configUuids(string $table, int $limit): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            'select ' . $this->q('uuid') . ' from ' . $this->q($table) . ' order by ' . $this->q('created') . ' desc, ' . $this->q('uuid') . ' desc limit ' . $limit,
        ));
    }

    /**
     * One row of a collection table by its uuid: uuid, id, contents; null when it is gone.
     *
     * @param string $table The collection table
     * @param string $uuid The row's uuid
     *
     * @return array{uuid: string, id: string, contents: string}|null The row, or null when it is gone
     */
    public function row(string $table, string $uuid): ?array
    {
        $row = $this->connection->fetchAssociative(
            'select ' . $this->q('uuid') . ' as uuid, ' . $this->q('_id') . ' as id, ' . $this->q('contents') . ' as contents from ' . $this->q($table)
            . ' where ' . $this->q('uuid') . ' = ' . $this->param($table, 'uuid'),
            [$uuid],
        );

        return $row === false ? null : ['uuid' => (string) $row['uuid'], 'id' => (string) $row['id'], 'contents' => (string) $row['contents']];
    }

    /**
     * The rows of a table (0 when it does not exist): only when the copier makes a progress row.
     */
    public function count(string $table): int
    {
        return $this->has($table) ? (int) $this->connection->fetchOne('select count(*) from ' . $this->q($table)) : 0;
    }

    /**
     * Renames every table to its new name in ONE statement (atomic on MySQL 8 and MariaDB 10.6),
     * waiting at most $waitSeconds for the tables: the session's `lock_wait_timeout` is set for that
     * one statement and restored afterwards (also when it fails). False when the wait ran out (MySQL
     * and MariaDB both raise error 1205 for a RENAME TABLE that waited for a metadata lock): nothing
     * was renamed. Every other failure is thrown.
     *
     * A 1.x schema's `site_metadata`, `site_search`, `config_metadata` and `config_search` have
     * foreign keys to an `_id` column that is only indexed, not unique. MySQL 8.4 refuses to rename
     * a table with such a key (nothing is renamed), and the database user may not be allowed to
     * change that setting, so the server is not asked to allow it. Only then, and only for the keys
     * it refuses, the keys are dropped (one metadata-only statement each, no row is touched) and the
     * rename is made again. Keys to a unique column, and every key on a server that accepts them,
     * stay. A step that stops after some of the drops leaves the rest to the next step's first
     * refusal.
     *
     * @param array<string, string>        $names   old name => new name
     * @param int $waitSeconds The most seconds to wait for the tables' metadata locks (at least 1)
     * @param (\Closure(list<string>): void)|null $dropped called with `<table>.<constraint>` of the keys dropped
     *
     * @return bool True when every table was renamed; false when the wait ran out and nothing was renamed
     */
    public function rename(array $names, int $waitSeconds, ?\Closure $dropped = null): bool
    {
        if ($names === []) {
            return true;
        }
        $pairs = [];
        foreach ($names as $from => $to) {
            $pairs[] = $this->q($from) . ' to ' . $this->q($to);
        }
        $statement = 'rename table ' . implode(', ', $pairs);
        $previous = (int) $this->connection->fetchOne('select @@session.lock_wait_timeout');
        $this->connection->executeStatement('set session lock_wait_timeout = ' . max(1, $waitSeconds));
        $failure = null;
        try {
            try {
                $this->connection->executeStatement($statement);
            } catch (DriverException $e) {
                if ($e->getCode() !== self::FOREIGN_KEY_TO_NON_UNIQUE_KEY) {
                    throw $e;
                }
                $keys = $this->refusedForeignKeys(array_keys($names));
                if ($keys === []) {
                    throw $e;
                }
                $done = [];
                foreach ($keys as [$table, $constraint]) {
                    $this->connection->executeStatement('alter table ' . $this->q($table) . ' drop foreign key ' . $this->q($constraint));
                    $done[] = $table . '.' . $constraint;
                }
                if ($dropped !== null) {
                    $dropped($done);
                }
                $this->connection->executeStatement($statement);
            }

            return true;
        } catch (LockWaitTimeoutException) {
            return false;
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            try {
                $this->connection->executeStatement('set session lock_wait_timeout = ' . max(1, $previous));
            } catch (\Throwable $restore) {
                if ($failure === null) {
                    throw $restore;
                }
                // The failure of the rename is what the caller needs (a lost connection fails both).
            }
        }
    }

    /**
     * The foreign keys of these tables to a column of one of them that no unique index covers
     * alone: `[table, constraint]` of each, the ones MySQL 8.4 refuses to carry through a rename.
     *
     * @param list<string> $tables The tables being renamed; only keys between two of them count
     *
     * @return list<array{0: string, 1: string}> `[table, constraint]` of each key MySQL refuses; empty when there is none
     */
    private function refusedForeignKeys(array $tables): array
    {
        $wanted = array_flip(array_map('strtolower', $tables));
        /** @var array<string, array{table: string, constraint: string, parent: string, columns: list<string>}> $keys */
        $keys = [];
        foreach ($this->connection->fetchAllNumeric(
            'select table_name, constraint_name, referenced_table_name, referenced_column_name from information_schema.key_column_usage'
            . ' where table_schema = database() and referenced_table_schema = database() and referenced_table_name is not null order by table_name, constraint_name, ordinal_position',
        ) as [$table, $constraint, $parent, $column]) {
            if (!isset($wanted[strtolower((string) $table)]) || !isset($wanted[strtolower((string) $parent)])) {
                continue;
            }
            $key = strtolower((string) $table) . '.' . (string) $constraint;
            $keys[$key] ??= ['table' => (string) $table, 'constraint' => (string) $constraint, 'parent' => (string) $parent, 'columns' => []];
            $keys[$key]['columns'][] = strtolower((string) $column);
        }
        if ($keys === []) {
            return [];
        }
        // The unique indexes of each parent, as the sorted list of their columns.
        $unique = [];
        $indexes = [];
        foreach ($this->connection->fetchAllNumeric(
            'select table_name, index_name, non_unique, column_name from information_schema.statistics where table_schema = database() order by table_name, index_name, seq_in_index',
        ) as [$table, $index, $nonUnique, $column]) {
            if ((int) $nonUnique === 0) {
                $indexes[strtolower((string) $table)][(string) $index][] = strtolower((string) $column);
            }
        }
        foreach ($indexes as $table => $byIndex) {
            foreach ($byIndex as $columns) {
                sort($columns);
                $unique[$table][] = $columns;
            }
        }
        $refused = [];
        foreach ($keys as $key) {
            $columns = $key['columns'];
            sort($columns);
            if (!in_array($columns, $unique[strtolower($key['parent'])] ?? [], true)) {
                $refused[] = [$key['table'], $key['constraint']];
            }
        }

        return $refused;
    }

    /**
     * The `where` clause that starts a uuid-ordered listing after a uuid.
     *
     * @param string $table The collection table
     * @param string|null $after The uuid to start after
     *
     * @return string The clause, with one placeholder; empty when $after is null
     */
    private function after(string $table, ?string $after): string
    {
        return $after === null ? '' : ' where ' . $this->q('uuid') . ' > ' . $this->param($table, 'uuid');
    }

    /**
     * The placeholders for a list of values compared with a column, each converted to the column's character set and collation.
     *
     * @param string $table The table the column is in
     * @param string $column The column the values are compared with
     * @param int $count How many values
     *
     * @return string The placeholders, separated by commas
     */
    private function params(string $table, string $column, int $count): string
    {
        return implode(', ', array_fill(0, $count, $this->param($table, $column)));
    }

    /**
     * `<expression>` of the `_search` rows of these ids, keyed by the id asked for: the row whose
     * `_id` is the same bytes, else one equal to it ignoring case (what 1.x's join matched).
     *
     * @param string $searchTable The `_search` table
     * @param list<string> $ids The `_id`s to look up
     * @param string $expression The SQL expression to select for each row
     *
     * @return array<string, mixed> `_id` as asked for => the expression's value; an id with no row is left out
     */
    private function bySearchId(string $searchTable, array $ids, string $expression): array
    {
        if ($ids === [] || !$this->has($searchTable)) {
            return [];
        }
        $ids = array_values(array_unique($ids));
        $found = [];
        foreach ($this->connection->fetchAllNumeric(
            'select ' . $this->q('_id') . ', ' . $expression . ' from ' . $this->q($searchTable) . ' where ' . $this->q('_id') . ' in (' . $this->params($searchTable, '_id', count($ids)) . ')',
            $ids,
        ) as [$id, $value]) {
            $found[(string) $id] = $value;
        }
        $result = [];
        $folded = [];
        foreach ($found as $id => $value) {
            $folded[mb_strtolower((string) $id)] ??= $value;
        }
        foreach ($ids as $id) {
            if (array_key_exists($id, $found)) {
                $result[$id] = $found[$id];
            } elseif (array_key_exists(mb_strtolower($id), $folded)) {
                $result[$id] = $folded[mb_strtolower($id)];
            }
        }

        return $result;
    }

    /**
     * Quotes a table or column name for this database.
     *
     * @param string $name The name to quote
     */
    private function q(string $name): string
    {
        return $this->dialect->quoteIdentifier($name);
    }
}
