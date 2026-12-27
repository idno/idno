<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The references the upgrade could not convert (`idno_upgrade_unresolved`): a stored value that names no record, a record of the wrong kind, or two records.
 * Each is left in its document exactly as it was, and is listed here so that an administrator can see it. The list is written inside the batch that found the
 * reference, and a reference already listed is not listed again, so a batch run twice (or a whole conversion run again) adds nothing.
 *
 * A plain helper of the upgrade, built with new.
 */
final class UnresolvedReferences
{
    public const TABLE = 'idno_upgrade_unresolved';

    /** The longest value kept, in bytes: a public id is at most 255 characters. */
    private const MAX_VALUE_BYTES = 1000;

    /**
     * @param Connection $connection The database the list is kept in
     */
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Lists a reference (once): whether it was added now (false when it was listed already).
     */
    public function record(string $collection, string $recordId, string $field, string $value): bool
    {
        $value = self::bounded($value);
        $field = mb_strcut($field, 0, 255, 'UTF-8');
        // The database finds the candidates (MySQL and MariaDB compare as the column says: capitals, accents and trailing spaces count as equal); PHP decides
        $candidates = $this->connection->fetchFirstColumn(
            'select `value` from `' . self::TABLE . '` where `collection` = ? and `record_id` = ? and `field` = ? and `value` = ?',
            [$collection, $recordId, $field, $value],
        );
        foreach ($candidates as $candidate) {
            if ((string) $candidate === $value) {
                return false;
            }
        }
        $this->connection->executeStatement(
            'insert into `' . self::TABLE . '` (`collection`, `record_id`, `field`, `value`) values (?, ?, ?, ?)',
            [$collection, $recordId, $field, $value],
        );

        return true;
    }

    /**
     * How many references are listed.
     */
    public function count(): int
    {
        return (int) $this->connection->fetchOne('select count(*) from `' . self::TABLE . '`');
    }

    /**
     * The first rows, oldest first, with what a person may read: the values have control characters replaced and a bounded length.
     *
     * @param  int $limit  How many rows to give, from 1 to 1000
     * @param  int $offset How many rows to skip
     * @return list<array{collection: string, record_id: string, field: string, value: string}> The rows, with each value made printable; empty when there are none
     */
    public function first(int $limit, int $offset = 0): array
    {
        $limit = max(1, min(1000, $limit));
        $rows = $this->connection->fetchAllAssociative(
            'select `collection`, `record_id`, `field`, `value` from `' . self::TABLE . '` order by `n` limit ? offset ?',
            [$limit, max(0, $offset)],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return array_map(static fn (array $row): array => [
            'collection' => self::printable((string) $row['collection'], 32),
            'record_id' => self::printable((string) $row['record_id'], 36),
            'field' => self::printable((string) $row['field'], 80),
            'value' => self::printable((string) $row['value'], 200),
        ], $rows);
    }

    /**
     * Text for a person or a log: control characters replaced, valid UTF-8, at most $bytes bytes (an ellipsis marks a cut).
     */
    public static function printable(string $text, int $bytes): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        // C0, DEL and the C1 controls (U+0080 to U+009F): a terminal acts on them
        $text = (string) preg_replace('/[\x00-\x1f\x7f\x{80}-\x{9f}]/u', ' ', $text);
        if (strlen($text) <= $bytes) {
            return $text;
        }

        return mb_strcut($text, 0, max(0, $bytes - 3), 'UTF-8') . '...';
    }

    /**
     * The value cut to the longest kept, at a character boundary, with invalid UTF-8 replaced.
     */
    private static function bounded(string $value): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        return mb_strcut($value, 0, self::MAX_VALUE_BYTES, 'UTF-8');
    }
}
