<?php

declare(strict_types=1);

namespace Idno\Data;

/**
 * A stand-in for the removed old SQL backend, under its class name (Idno\Data\MySQL): what an
 * upgrade that overwrites files without deleting any leaves behind. Not autoloaded: only
 * Tests/Kernel/boot_db_backend.php loads it, before the application boots, when the environment
 * asks for it (IDNO_TEST_OLD_BACKEND_STAND_IN=1). It records whether it was ever constructed.
 */
final class MySQL extends \Idno\Core\DataConcierge
{
    public static bool $constructed = false;

    /** Records that the stand-in was made, so the test can tell whether the application ever built the old backend. */
    public function __construct()
    {
        self::$constructed = true;
        parent::__construct();
    }

    /**
     * Stores nothing.
     *
     * @param string $collection The collection to save into.
     * @param array $array The record's fields.
     * @return false Always, as nothing is saved.
     */
    function saveRecord($collection, $array)
    {
        return false;
    }

    /**
     * Finds nothing.
     *
     * @param string $uuid The record's public id.
     * @param string $collection The collection to read from.
     * @return false Always, as the stand-in holds no records.
     */
    function getRecordByUUID($uuid, $collection = 'entities')
    {
        return false;
    }

    /**
     * Gives the id back as it is.
     *
     * @param string $id A record's `_id`.
     * @return string The same id.
     */
    function processID($id)
    {
        return $id;
    }

    /**
     * Finds nothing.
     *
     * @param string $id The record's `_id`.
     * @param string $collection The collection to read from.
     * @return false Always, as the stand-in holds no records.
     */
    function getRecord($id, $collection = 'entities')
    {
        return false;
    }

    /**
     * Finds nothing.
     *
     * @param string $collection The collection to read from.
     * @return false Always, as the stand-in holds no records.
     */
    function getAnyRecord($collection = 'entities')
    {
        return false;
    }

    /**
     * Finds no objects.
     *
     * @param string
     * array $subtypes The entity classes to look for.
     * @param array $search Extra search terms.
     * @param array $fields The field names to return.
     * @param int $limit The most records to return.
     * @param int $offset How many records to skip.
     * @param string $collection The collection to query.
     * @param array $readGroups The access groups to check.
     * @return array An empty list, as the stand-in holds no records.
     */
    function getObjects($subtypes = '', $search = array(), $fields = array(), $limit = 10, $offset = 0, $collection = 'entities', $readGroups = [])
    {
        return [];
    }

    /**
     * Finds no records.
     *
     * @param array $fields The field names to return.
     * @param array $parameters The query parameters.
     * @param int $limit The most records to return.
     * @param int $offset How many records to skip.
     * @param string $collection The collection to query.
     * @return false Always, as the stand-in holds no records.
     */
    function getRecords($fields, $parameters, $limit, $offset, $collection = 'entities')
    {
        return false;
    }

    /**
     * Exports nothing.
     *
     * @param string $collection The collection to export.
     * @param int $limit How many records to include.
     * @param int $offset How many records to skip.
     * @return false Always, as the stand-in holds no records.
     */
    function exportRecords($collection = 'entities', $limit = 10, $offset = 0)
    {
        return false;
    }

    /**
     * Counts no objects.
     *
     * @param string
     * array $subtypes The entity classes to count.
     * @param array $search Extra search terms.
     * @param string $collection The collection to query.
     * @return int Zero, as the stand-in holds no records.
     */
    function countObjects($subtypes = '', $search = array(), $collection = 'entities')
    {
        return 0;
    }

    /**
     * Counts no records.
     *
     * @param array $parameters The query parameters.
     * @param string $collection The collection to query.
     * @return int Zero, as the stand-in holds no records.
     */
    function countRecords($parameters, $collection = 'entities')
    {
        return 0;
    }

    /**
     * Deletes nothing.
     *
     * @param string $id The record's `_id`.
     * @param string $collection The collection to remove from.
     * @return false Always, as the stand-in holds no records.
     */
    function deleteRecord($id, $collection = 'entities')
    {
        return false;
    }

    /**
     * Deletes nothing.
     *
     * @param string $collection The collection to empty.
     * @return false Always, as the stand-in holds no records.
     */
    function deleteAllRecords($collection)
    {
        return false;
    }

    /**
     * Has no file store.
     *
     * @return false Always.
     */
    function getFilesystem()
    {
        return false;
    }

    /**
     * Makes no search criteria.
     *
     * @param string $query The words that were searched for.
     * @return array An empty list of criteria.
     */
    function createSearchArray($query)
    {
        return [];
    }

    /**
     * Formats a timestamp as a `Y-m-d H:i:s` date.
     *
     * @param int $timestamp Seconds since 1970.
     * @return string The date in `Y-m-d H:i:s` form.
     */
    function formatDate($timestamp)
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
