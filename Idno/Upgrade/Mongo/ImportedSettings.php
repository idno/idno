<?php

declare(strict_types=1);

namespace Idno\Upgrade\Mongo;

use Doctrine\DBAL\Connection;
use Idno\Storage\Platform\Dialect;
use Idno\Storage\SettingsRecordStore;

/**
 * One setting of the imported site's `idno_settings` table, read and written as SettingsRecordStore lays the table out (a row for each key, its value as JSON, its
 * `position` after the last), on any database the import runs on. The import writes the settings itself, while the legacy application is not booted.
 *
 * Built with new by the importer: not a container service.
 */
final class ImportedSettings
{
    /**
     * @param Connection $target the connection to the database the site is imported into
     * @param Dialect $dialect quotes the table and column names for that database
     */
    public function __construct(private readonly Connection $target, private readonly Dialect $dialect)
    {
    }

    /**
     * The decoded value of the setting, or null when there is none.
     */
    public function get(string $name): mixed
    {
        $value = $this->target->fetchOne(
            'select ' . $this->dialect->quoteIdentifier('value') . ' from ' . $this->dialect->quoteIdentifier(SettingsRecordStore::TABLE) . ' where ' . $this->dialect->quoteIdentifier('name') . ' = ?',
            [$name],
        );

        return is_string($value) ? json_decode($value, true) : null;
    }

    /**
     * Writes the setting: its row is replaced, or added after the last.
     *
     * @throws \InvalidArgumentException when the table cannot hold it
     */
    public function put(string $name, mixed $value): void
    {
        $json = SettingsRecordStore::rowsOf([$name => $value])[$name];
        $table = $this->dialect->quoteIdentifier(SettingsRecordStore::TABLE);
        $nameColumn = $this->dialect->quoteIdentifier('name');
        $exists = $this->target->fetchOne('select 1 from ' . $table . ' where ' . $nameColumn . ' = ?', [$name]);
        if ($exists !== false) {
            $this->target->executeStatement('update ' . $table . ' set ' . $this->dialect->quoteIdentifier('value') . ' = ? where ' . $nameColumn . ' = ?', [$json, $name]);

            return;
        }
        $position = (int) $this->target->fetchOne('select coalesce(max(' . $this->dialect->quoteIdentifier('position') . ') + 1, 0) from ' . $table);
        $this->target->executeStatement(
            'insert into ' . $table . ' (' . implode(', ', array_map($this->dialect->quoteIdentifier(...), SettingsRecordStore::COLUMNS)) . ') values (?, ?, ?)',
            [$name, $json, (string) $position],
        );
    }
}
