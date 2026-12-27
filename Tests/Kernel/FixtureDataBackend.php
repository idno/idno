<?php

namespace Tests\Kernel;

/**
 * A database backend class as a plugin would supply one, for RepositoryDataConciergeTest (through
 * boot_db_backend.php): a site whose `database` names it gets it as db(), built by the legacy
 * Idno::componentFactory(). It stores nothing; it only answers enough for the site to boot (a
 * stored config with a site secret, so that Config::load() does not try to save one).
 */
class FixtureDataBackend extends \Idno\Core\DataConcierge
{
    /**
     * Stores nothing; reports that no record was saved.
     *
     * @param string $collection The collection the record would go to; ignored.
     * @param array $array The record that would be stored; ignored.
     * @return false Always: nothing is stored.
     */
    function saveRecord($collection, $array)
    {
        return false;
    }

    /**
     * Finds nothing; there is never a record for a UUID.
     *
     * @param string $uuid The UUID asked for; ignored.
     * @param string $collection The collection asked in; ignored.
     * @return false Always: there is no such record.
     */
    function getRecordByUUID($uuid, $collection = 'entities')
    {
        return false;
    }

    /**
     * Hands the id back unchanged.
     *
     * @param string $id The record id.
     * @return string The same id.
     */
    function processID($id)
    {
        return $id;
    }

    /**
     * Finds nothing; there is never a record for an id.
     *
     * @param string $id The record id asked for; ignored.
     * @param string $collection The collection asked in; ignored.
     * @return false Always: there is no such record.
     */
    function getRecord($id, $collection = 'entities')
    {
        return false;
    }

    /**
     * The stored configuration (with a made-up site secret, so the site does not try to save one) for the config collection; nothing for any other.
     *
     * @param string $collection The collection asked in.
     * @return array|false The configuration record for `config`, otherwise false.
     */
    function getAnyRecord($collection = 'entities')
    {
        return $collection === 'config' ? ['site_secret' => 'fixture-not-a-secret'] : false;
    }

    /**
     * Finds no objects.
     *
     * @param string|array $subtypes The entity classes asked for; ignored.
     * @param array $search Extra search terms; ignored.
     * @param array $fields The field names asked for; ignored.
     * @param int $limit How many objects were asked for; ignored.
     * @param int $offset How many were to be skipped; ignored.
     * @param string $collection The collection asked in; ignored.
     * @param array $readGroups The access groups to check; ignored.
     * @return array Always an empty array.
     */
    function getObjects($subtypes = '', $search = array(), $fields = array(), $limit = 10, $offset = 0, $collection = 'entities', $readGroups = [])
    {
        return [];
    }

    /**
     * Finds no records.
     *
     * @param array $fields The field names asked for; ignored.
     * @param array $parameters The query parameters; ignored.
     * @param int $limit How many records were asked for; ignored.
     * @param int $offset How many were to be skipped; ignored.
     * @param string $collection The collection asked in; ignored.
     * @return false Always: there are no records.
     */
    function getRecords($fields, $parameters, $limit, $offset, $collection = 'entities')
    {
        return false;
    }

    /**
     * Exports nothing.
     *
     * @param string $collection The collection to export; ignored.
     * @param int $limit How many records to include; ignored.
     * @param int $offset How many records to skip; ignored.
     * @return false Always: there is nothing to export.
     */
    function exportRecords($collection = 'entities', $limit = 10, $offset = 0)
    {
        return false;
    }

    /**
     * Counts no objects: always zero.
     *
     * @param string|array $subtypes The entity classes asked for; ignored.
     * @param array $search Extra search terms; ignored.
     * @param string $collection The collection asked in; ignored.
     * @return int Always zero.
     */
    function countObjects($subtypes = '', $search = array(), $collection = 'entities')
    {
        return 0;
    }

    /**
     * Counts no records: always zero.
     *
     * @param array $parameters The query parameters; ignored.
     * @param string $collection The collection asked in; ignored.
     * @return int Always zero.
     */
    function countRecords($parameters, $collection = 'entities')
    {
        return 0;
    }

    /**
     * Deletes nothing; reports that no record was deleted.
     *
     * @param string $id The record id; ignored.
     * @param string $collection The collection; ignored.
     * @return false Always: nothing is deleted.
     */
    function deleteRecord($id, $collection = 'entities')
    {
        return false;
    }

    /**
     * Deletes nothing; reports that no record was deleted.
     *
     * @param string $collection The collection; ignored.
     * @return false Always: nothing is deleted.
     */
    function deleteAllRecords($collection)
    {
        return false;
    }

    /**
     * Has no file system.
     *
     * @return false Always: there is no file system.
     */
    function getFilesystem()
    {
        return false;
    }

    /**
     * Wraps the query in the search array the site expects.
     *
     * @param string $query The text searched for.
     * @return array The query in a list under the search key.
     */
    function createSearchArray($query)
    {
        return ['$search' => [$query]];
    }

    /**
     * Formats a time the way a database stores a date and time.
     *
     * @param int $timestamp The Unix time to format.
     * @return string The date and time as `Y-m-d H:i:s`.
     */
    function formatDate($timestamp)
    {
        return date('Y-m-d H:i:s', $timestamp);
    }
}
