<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Storage\SettingsRecordStore;

/**
 * The access key and secret of object storage (`aws_key`, `aws_secret`, and the older environment group's `aws_s3_*`) a 1.x site may have saved with its settings. They are boot settings now (config.ini
 * or the environment): nothing reads them from the stored settings, and a secret has no business in the database, in its backups or in an export. The upgrade
 * removes them from the stored settings. It never reads one back to anyone: what it reports is how many there were.
 *
 * A plain helper of the upgrade, built with new.
 */
final class StoredStorageCredentials
{
    /** The settings that hold a credential of the storage service. */
    public const NAMES = ['aws_key', 'aws_secret', 'aws_s3_access_key_id', 'aws_s3_secret_access_key', 'target_aws_key', 'target_aws_secret', 'aws_session_token', 'target_aws_session_token'];

    /** The prefix of the settings of a Cloudcube service (any name starting with it, in any letter case, is a credential or an address of one). */
    private const CLOUDCUBE_PREFIX = 'cloudcube_';

    /**
     * @param Connection $db The new site's database connection, where the settings are stored
     */
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * A 1.x configuration document without the credentials (for the copy kept in the upgrade's rejects, which is the upgrade's own table: the 1.x table is
     * never written). A document that is not a JSON object is returned as it is.
     */
    public static function without(string $contents): string
    {
        $document = json_decode($contents, true);
        if (!is_array($document) || array_is_list($document)) {
            return $contents;
        }
        $kept = array_filter($document, static fn (int|string $name): bool => !self::isCredential((string) $name), ARRAY_FILTER_USE_KEY);
        if (count($kept) === count($document)) {
            return $contents;
        }
        $encoded = json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return $encoded === false ? $contents : $encoded;
    }

    /**
     * Removes the stored credentials.
     *
     * @return array{rows: int, values: int} the settings removed, and how many of them held a value (an empty one is removed too, and says nothing)
     */
    public function remove(): array
    {
        $table  = '`' . SettingsRecordStore::TABLE . '`';
        $marks  = implode(', ', array_fill(0, count(self::NAMES), '?'));
        // `like` matches any letter case and takes `_` for any character: the prefix is checked again in PHP
        $found  = $this->db->fetchAllKeyValue('select `name`, `value` from ' . $table . ' where `name` in (' . $marks . ') or `name` like ?', [...self::NAMES, 'cloudcube%']);
        $stored = array_filter($found, static fn (int|string $name): bool => self::isCredential((string) $name), ARRAY_FILTER_USE_KEY);
        if ($stored === []) {
            return ['rows' => 0, 'values' => 0];
        }
        $values = 0;
        foreach ($stored as $json) {
            $value = json_decode((string) $json, true);
            if (is_string($value) && trim($value) !== '') {
                ++$values;
            }
        }
        $names = array_map('strval', array_keys($stored));
        $this->db->executeStatement('delete from ' . $table . ' where `name` in (' . implode(', ', array_fill(0, count($names), '?')) . ')', $names);

        return ['rows' => count($stored), 'values' => $values];
    }

    /**
     * Whether a setting name is a storage credential: one of NAMES, or any name that starts with `cloudcube_` in any letter case.
     *
     * @param string $name The setting's name
     */
    private static function isCredential(string $name): bool
    {
        return in_array($name, self::NAMES, true) || stripos($name, self::CLOUDCUBE_PREFIX) === 0;
    }
}
