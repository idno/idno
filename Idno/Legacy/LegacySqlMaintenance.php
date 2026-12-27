<?php

// No strict_types here, on purpose: this is legacy backend code, and it passes database values to
// PHP functions loosely.

namespace Idno\Legacy;

use Doctrine\DBAL\Connection;

/**
 * The SQL the legacy db() API needs beyond the record store, for RepositoryDataConcierge: optimize() (a statistics refresh, not a rebuild), export()
 * of table rows as SQL, and the connection check of reconnectIfNeeded(), on the tables of the schema migrations. It runs on the native PDO of the
 * shared DBAL connection.
 *
 * Not a container service: RepositoryDataConcierge builds it.
 */
final class LegacySqlMaintenance
{
    /** The tables optimize() works on: the collections, the settings and the sessions. */
    public const TABLES = ['idno_entities', 'idno_reader', 'idno_site', 'idno_settings', 'idno_sessions'];

    /**
     * Refreshes the statistics the database keeps about its tables: on MySQL and MariaDB `analyze table` on each of TABLES, which refreshes the index statistics
     * the query planner uses without rebuilding the table or blocking writes; SQLite's
     * `pragma optimize`. Not `optimize table`: on InnoDB that rebuilds the whole table (a copy that
     * holds up writes, and with the full-text index and the generated columns of the collection
     * tables a long one). A failure is written to PHP's error log and ends the work. Always returns false.
     *
     * @param \PDO $client The database connection to work on
     * @return false Always false
     */
    public function optimize(\PDO $client)
    {
        try {
            if ($client->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $client->query('pragma optimize');
            } else {
                foreach (self::TABLES as $table) {
                    $client->query("analyze table {$table}")->fetchAll();
                }
            }
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return false;
    }

    /**
     * Exports a page of a table's rows as SQL: one `insert into <table> (<columns>) values (<values>);` line per row, each followed by
     * an empty line, in the table's own order; '' for a page past the end. Only the columns given are
     * exported (never a generated column, which an insert cannot set). The table and the columns
     * must already be sanitised. Values are quoted by the same PDO. False, logged through $logger,
     * when a statement fails (a table that does not exist, for example).
     *
     * @param \PDO                     $client  the database connection the rows are read from, and whose quoting is used for the values
     * @param string                   $table   the sanitised table name
     * @param list<string>             $columns the columns to export
     * @param int                      $limit   how many rows the page holds
     * @param int                      $offset  how many rows to skip
     * @param \Psr\Log\LoggerInterface $logger  the site's logger (legacy: Idno::site()->logging())
     *
     * @return bool|string the SQL text ('' for a page past the end), false when a statement failed
     */
    public function export(\PDO $client, $table, array $columns, $limit, $offset, \Psr\Log\LoggerInterface $logger)
    {
        try {
            $limit = (int)$limit;
            $offset = (int)$offset;

            $file   = tempnam(\Idno\Core\Idno::site()->config()->getTempDir(), 'sqldump');
            /* @var \PDO $client */
            $select = implode(', ', array_map(static fn ($column) => '`' . $column . '`', $columns));
            $statement = $client->prepare("select {$select} from {$table} limit {$offset},{$limit}");
            $output    = '';
            if ($response = $statement->execute()) {
                while ($object = $statement->fetch(\PDO::FETCH_ASSOC)) {
                    $fields = array_keys($object);
                    $fields = array_map(
                        function ($v) {
                            return '`' . $v . '`';
                        }, $fields
                    );
                    $object = array_map(
                        function ($v) use ($client) {
                            return $client->quote((string)$v);
                        }, $object
                    );
                    $line   = 'insert into ' . $table . ' ';
                    $line .= '(' . implode(',', $fields) . ')';
                    $line .= ' values ';
                    $line .= '(' . implode(',', $object) . ');';
                    $output .= $line . "\n";
                    $output .= "\n";
                    unset($object);
                    unset($fields);
                    gc_collect_cycles();    // Clean memory
                }
            }

            return $output;
        } catch (\Exception $e) {
            $logger->error($e->getMessage());

            return false;
        }
    }

    /**
     * Checks that the connection is alive and, when it is not
     * (a long-running worker can outlive the server's wait_timeout), closes it so that DBAL opens a
     * new one. Returns the native PDO to use from now on (the same one when the connection was alive).
     * A failure to reconnect is thrown.
     *
     * @param Connection $connection The database connection to check
     * @return \PDO The native connection to use from now on
     */
    public function reconnectIfNeeded(Connection $connection): \PDO
    {
        try {
            $connection->getNativeConnection()->query('SELECT 1');
        } catch (\Exception $e) {
            error_log('MySQL connection lost, reconnecting: ' . $e->getMessage());
            $connection->close();
        }

        return $connection->getNativeConnection();
    }
}
