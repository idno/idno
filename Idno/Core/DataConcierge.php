<?php

    /**
     * The legacy database interface: the methods old code and plugins call to save, find, count and delete records.
     *
     * Records live in named collections (`entities` for posts and members, plus `config`, `site` and a few others), each a
     * list of arrays with an `_id`. Idno\Legacy\RepositoryDataConcierge serves this interface on the storage layer, and is
     * the one a site uses. A backend class a plugin supplies may extend this and implement the abstract methods. New code
     * takes the storage services it needs through its constructor instead.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Ramsey\Uuid\Uuid;

    /**
     * The base class of the legacy database interface that the records of the site are read and written through.
     */
    abstract class DataConcierge extends \Idno\Common\Component
    {

        protected $client;

        private $ignoreAccess = false;

        /**
         * Performs database optimizations, depending on engine. This base class does nothing.
         *
         * @return bool Always true here.
         */
        function optimize()
        {
            return true;
        }

        /**
         * Returns an instance of the database client reference variable
         *
         * @return mixed The backend's native client
         */
        function getClient()
        {
            return $this->client;
        }

        /**
         * Saves an entity to its collection.
         *
         * @param \Idno\Common\Entity $object The entity to save
         * @return mixed|false The record's `_id` on success. False when it is not an entity, has no collection, or could not be saved.
         */

        function saveObject($object)
        {
            if ($object instanceof \Idno\Common\Entity) {
                if ($collection = $object->getCollection()) {
                    $array = $object->saveToArray();

                    return $this->saveRecord($collection, $array);
                }
            }

            return false;
        }


        /**
         * Retrieves an entity by its public id (UUID), as an object of its own class.
         *
         * @param  string $uuid The record's public id (the bundled backend takes the record id here)
         * @return \Idno\Common\Entity | false False when there is no such record, its class is not available, or the
         *         current user may not read it.
         */

        function getObject($uuid)
        {
            if ($result = $this->getRecordByUUID($uuid)) {
                if ($object = $this->rowToEntity($result)) {
                    if ($object->canRead()) {
                        return $object;
                    }
                }
            }

            return false;
        }


        /**
         * Retrieves one object from a collection, whichever the backend returns first, without a permission check.
         *
         * @param  string $collection The collection to read from
         * @return \Idno\Common\Entity | false False when the collection is empty or the record's class is not available.
         */
        function getAnyObject($collection = 'entities')
        {
            if ($row = $this->getAnyRecord($collection)) {
                if ($obj = $this->rowToEntity($row)) {
                    return $obj;
                }
            }
            return false;
        }

        /**
         * Turns the access checks of reads on or off. While they are off, listings include unpublished and private
         * records. Put the previous value back when done: `$old = $db->setIgnoreAccess(true); ... $db->setIgnoreAccess($old);`
         *
         * @param  bool $value True to ignore
         * @return bool The previous value
         */
        function setIgnoreAccess($value = true)
        {
            $old = $this->ignoreAccess;

            $this->ignoreAccess = $value;

            return $old;
        }

        /**
         * Whether access checks are being ignored (see setIgnoreAccess()).
         *
         * @return bool True when access checks are being ignored
         */
        function getIgnoreAccess()
        {
            return $this->ignoreAccess;
        }

        /**
         * Should a retrieved object be left out of getObjects() results because it is
         * unpublished (a draft, for example) and the current user is neither its owner nor
         * an admin? This makes an unpublished entity as invisible as one the user has no
         * access to. Nothing is hidden while access controls are being ignored.
         *
         * @param  \Idno\Common\Entity|false $object The record just read; false (nothing read) is never hidden
         * @return bool True when the record is an unpublished entity the current user may not see
         */
        protected function isHiddenByPublishStatus($object)
        {
            if ($this->getIgnoreAccess()) {
                return false;
            }

            return ($object instanceof \Idno\Common\Entity) && $object->isHiddenByPublishStatus();
        }

        /**
         * Check if the database connection is still alive and reconnect
         * if it has timed out.  Long-running processes (e.g. the async
         * event queue worker) may hold a connection open for longer than
         * the server's wait_timeout, causing "MySQL server has gone away"
         * (error 2006) on the next query.
         *
         * The default implementation is a no-op; database backends that
         * use persistent connections should override this.
         */
        function reconnectIfNeeded()
        {
            // No-op by default — backends override as needed.
        }

        /**
         * Saves a record to the specified database collection: inserts it, or replaces the one with the same `_id`.
         *
         * @param  string $collection The collection to save into
         * @param  array  $array      The record's fields, with its `_id`
         * @return string|false The record's id, or false when it could not be saved.
         */
        abstract function saveRecord($collection, $array);


        /**
         * Retrieves a record from the database by its public id (UUID)
         *
         * @param  string $uuid       The record's public id
         * @param  string $collection The collection to retrieve from (default: entities)
         * @return array|false The record, or a falsy value when there is none.
         */

        abstract function getRecordByUUID($uuid, $collection = 'entities');


        /**
         * Converts a database row into an object of the entity class named in its `entity_subtype`.
         *
         * @param  array $row A record as the database returns it
         * @return \Idno\Common\Entity | false False when the row names no class, or the class is not available (for example a removed plugin's).
         */
        function rowToEntity($row)
        {
            try {
                if (!empty($row['entity_subtype'])) {
                    if (class_exists($row['entity_subtype'])) {
                        $object = new $row['entity_subtype']();
                        $object->loadFromArray($row);

                        return $object;
                    }
                }
            } catch (\Error $e) {
                \Idno\Core\Idno::site()->logging()->error($e->getMessage());
            }

            return false;
        }

        /**
         * Turns an id into the form the backend stores it in.
         *
         * @param  string $id A record's `_id`
         * @return mixed The backend's own form of the id
         */
        abstract function processID($id);

        /**
         * Makes a new random id (a version 4 UUID) for a record.
         *
         * @return string The new id
         */
        function generateID() : string
        {
            return Uuid::uuid4();
        }

        /**
         * Retrieves a record from the database by its `_id`
         *
         * @param  string $id         The record's `_id`
         * @param  string $collection The collection name to retrieve from (default: 'entities')
         * @return array|false The record, or a falsy value when there is none.
         */

        abstract function getRecord($id, $collection = 'entities');

        /**
         * Retrieves one record from a collection, whichever the backend returns first. Used for collections that hold a
         * single record, such as `config`.
         *
         * @param  string $collection The collection to read from
         * @return array|false The record, or a falsy value when the collection is empty.
         */
        abstract function getAnyRecord($collection = 'entities');

        /**
         * Retrieve objects of a certain kind that we're allowed to see,
         * (or excluding kinds that we don't want to see),
         * in reverse chronological order
         *
         * @param  string|array $subtypes   String or array of entity classes we're allowed to see
         * @param  array        $search     Any extra search terms in array format (eg array('foo' => 'bar')) (default: empty)
         * @param  array        $fields     An array of fieldnames to return (leave empty for all; default: all)
         * @param  int          $limit      Maximum number of records to return (default: 10)
         * @param  int          $offset     Number of records to skip (default: 0)
         * @param  string       $collection Collection to query; default: entities
         * @param  array        $readGroups Which ACL groups should we check? (default: everything the user can see)
         * @return array|false Array of elements or false, depending on success
         */

        abstract function getObjects($subtypes = '', $search = array(), $fields = array(), $limit = 10, $offset = 0, $collection = 'entities', $readGroups = []);

        /**
         * Retrieves a set of records from the database with given parameters, in
         * reverse chronological order
         *
         * @param  array  $fields     Field names to return; the bundled backend ignores it
         * @param  array  $parameters Query parameters in the legacy search-array format
         * @param  int    $limit      Maximum number of records to return
         * @param  int    $offset     Number of records to skip
         * @param  string $collection The collection to interrogate (default: 'entities')
         * @return array|false The records, or false when there are none or the query failed
         */

        abstract function getRecords($fields, $parameters, $limit, $offset, $collection = 'entities');

        /**
         * Exports a page of a collection as JSON.
         *
         * @param  string $collection The collection to export
         * @param  int    $limit      How many records to include.
         * @param  int    $offset     How many records to skip.
         * @return bool|string The JSON, or false when the export failed.
         */
        abstract function exportRecords($collection = 'entities', $limit = 10, $offset = 0);

        /**
         * Count objects of a certain kind that we're allowed to see
         *
         * @param string|array $subtypes   String or array of entity classes we're allowed to see
         * @param array        $search     Any extra search terms in array format (eg array('foo' => 'bar')) (default: empty)
         * @param string       $collection Collection to query; default: entities
         * @return int|false The number of matching records, or false when the search could not be read or the query failed
         */
        abstract function countObjects($subtypes = '', $search = array(), $collection = 'entities');

        /**
         * Count the number of records that match the given parameters
         *
         * @param  array  $parameters Query parameters in the legacy search-array format
         * @param  string $collection The collection to interrogate (default: 'entities')
         * @return int|false The number of matching records, or false when the search could not be read or the query failed
         */
        abstract function countRecords($parameters, $collection = 'entities');

        /**
         * Removes one record from a collection.
         *
         * @param  string $id         The record's `_id`
         * @param  string $collection The collection to remove from (default: 'entities')
         * @return true|false True when the record was deleted (or was not there), false when the id is not valid or the database refused
         */
        abstract function deleteRecord($id, $collection = 'entities');

        /**
         * Removes every record of a collection. There is no undo.
         *
         * @param  string $collection The collection to empty
         * @return mixed True when the records were deleted, false when the name is empty or the database refused
         */
        abstract function deleteAllRecords($collection);

        /**
         * Remove a record from the database and say whether THIS call removed it. Of any number of callers at
         * once, exactly one is told true. A backend that cannot make the check and the removal one step (a class a
         * plugin supplies) falls back to reading the record and then removing it, which can tell two callers at
         * once yes.
         *
         * @param  string $id         The record's `_id`
         * @param  string $collection The collection the record is in (default: 'entities')
         * @return bool True when this call removed the record, false when there was no such record
         */
        function claimRecord($id, $collection = 'entities')
        {
            if (!$this->getRecord($id, $collection)) {
                return false;
            }

            return (bool) $this->deleteRecord($id, $collection);
        }

        /**
         * Run $work so that every write it makes to the database is kept or none is: when $work throws or returns
         * false they are all undone (the exception goes on). A backend that cannot (a class a plugin supplies)
         * runs $work with nothing undone.
         *
         * @param  callable $work What to run; it takes no arguments
         * @return mixed What $work returned
         */
        function atomically(callable $work)
        {
            return $work();
        }


        /**
         * The file store that goes with this database, for saving and retrieving files.
         *
         * @return bool|\Idno\Files\FileSystem False when the backend has none.
         */
        abstract function getFilesystem();

        /**
         * Turns a search phrase into the criteria array that getObjects() and countObjects() take as `$search`.
         *
         * @param  string $query The words the visitor typed.
         * @return array The search criteria for that text
         */
        abstract function createSearchArray($query);

        /**
         * Given a UNIX timestamp, returns a date suitable for use with the current db engine
         *
         * @param int $timestamp Seconds since 1970.
         * @return mixed The date in the form the backend stores dates
         */
        abstract function formatDate($timestamp);

        /**
         * Makes a collection name safe to use as a table or collection name by removing everything but letters, digits and underscores.
         *
         * @param  string $collection The name to clean
         * @return string Contents of $collection stripped of invalid characters.
         */
        protected function sanitiseCollection($collection)
        {
            return preg_replace("/[^a-zA-Z0-9\_]/", "", $collection);
        }

        /**
         * Utility function which normalises a variable into an array.
         * Sometimes you want to be sure you always have an array, but sometimes array values are saved as a single value if they e.g. contain only one value.
         * An empty value gives an empty array, a single value gives an array of that one value, and an array is returned as it is.
         *
         * @param mixed $variable The value to turn into an array
         * @return array The value as an array
         */
        public static function normaliseArray($variable)
        {

            $return = $variable;
            if (empty($return)) {
                $return = [];
            }
            if (!empty($return) && !is_array($return)) {
                $return = [$return];
            }

            return $return;
        }
    }

    /**
     * Helper function that returns the current database object
     *
     * @return \Idno\Core\DataConcierge The database object of the site
     */
    function db()
    {
        return \Idno\Core\Idno::site()->db();
    }

}
