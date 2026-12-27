<?php

/**
 * The base class of everything Idno stores and shows: posts, members, files, access groups, and the
 * content types plugins add.
 *
 * An entity is a bag of named values (its attributes) plus the rules for saving, finding, showing and
 * sharing it. You read and write attributes as properties: `$entity->title = 'Hello'` stores the
 * value, `$entity->title` reads it, and a property that was never set reads as null. Only the
 * attributes are saved, so anything you want to keep must be set as a property and saved with save().
 * `isset()` and `empty()` treat an attribute holding an empty value as not set.
 *
 * Every saved entity has a record id (`getID()`), which is what you store when one record refers to
 * another (an owner, an access group member). It also has a public id (`publicId()`), minted when it
 * is first saved, which is only for what other servers and feeds are told. Entities are public unless
 * setAccess() says otherwise, and a new entity is owned by whoever is signed in when it is built.
 *
 * To add a content type, extend this class (usually through a plugin's own base class), set a
 * `$retrieve_collection` if it lives apart from `entities`, and override what differs, such as
 * getTitle(), getDescription() or saveToArray(). The finders (`get()`, `getOne()`, `getByID()`,
 * `getFromAll()`) are static and search the calling class's records:
 *
 *     $note = new \IdnoPlugins\Text\Entry();
 *     $note->body = 'Hello, world';
 *     $note->setAccess('PUBLIC');
 *     $id = $note->save();
 *
 *     $same   = \IdnoPlugins\Text\Entry::getByID($id);
 *     $latest = \IdnoPlugins\Text\Entry::get(['owner' => $same->getOwnerID()], [], 10);
 *
 * Request values must reach the finders as text. The id and address finders return false for anything
 * else, so a value from a request cannot turn into a search condition.
 *
 * @package idno
 * @subpackage core
 */

namespace Idno\Common {

    use Idno\Core\Idno;
    use Idno\Core\Webmention;
    use Idno\Entities\User;

    /** The base class of every stored record: holds its attributes, saves and finds itself, and decides who may read and edit it. */
    #[\Idno\Storage\Attribute\AsEntity('entity')]
    #[\Idno\Storage\Attribute\IndexedField('slug')]
    #[\Idno\Storage\Attribute\IndexedField('shorturl')]
    #[\Idno\Storage\Attribute\IndexedField('url')]
    #[\Idno\Storage\Attribute\IndexedField('canonical')]
    abstract class Entity extends Component implements EntityInterface
    {
        // Which collection should this be stored in?
        private $collection = 'entities';
        static $retrieve_collection = 'entities';

        // Optional entity cache
        private static $entity_cache = [];

        // Whether the save in progress changes nothing but the annotations (see saveAnnotations()); never stored
        private $annotationsOnlySave = false;

        // Whether the save in progress changes nothing but what the site keeps for itself (see saveLocalChange()); never stored
        private $localOnlySave = false;

        // Store the entity's attributes
        private $attributes = array(
            'access' => 'PUBLIC' // All entites are public by default
        );

        /**
         * Builds an empty entity owned by the signed-in member, if there is one. Nothing is stored until
         * save() runs; a record loaded from the store is built the same way and then has its attributes
         * set over this.
         */

        function __construct()
        {
            if (\Idno\Core\Idno::site()->session()) {
                if ($user = \Idno\Core\Idno::site()->session()->currentUser()) {
                    $this->setOwner(\Idno\Core\Idno::site()->session()->currentUser());
                }
            }

            parent::__construct();
        }

        /**
         * Registers the listener that lets an entity be found by a `url` or `canonical` value on the
         * `object/getbyurl` event. It runs when an entity is built, and registers once for each class on
         * each event dispatcher, however many entities of the class are built.
         */
        public function registerEventHooks()
        {
            // Every entity that is built runs this, and every one that is hydrated is built: one listener
            // for each class on each dispatcher is all the lookup needs (a second one for the same class
            // asks the same questions and finds the same answer), and a closure for each object would keep
            // every entity a long-running process ever loaded alive, and be asked for each URL looked up.
            static $registered = null;
            $registered ??= new \WeakMap();
            $events = \Idno\Core\Idno::site()->events();
            if (isset($registered[$events][static::class])) {
                return;
            }
            $known = $registered[$events] ?? [];
            $known[static::class] = true;
            $registered[$events] = $known;

            // Attempt to find content by the address it was given (a `url` or `canonical` field); the address the site gives a post is found by the record resolver
            $events->addListener('object/getbyurl', static function (\Idno\Core\Event $event) {

                $url = $event->data()['url'];
                $object = $event->response();

                if (!empty($url) && empty($object)) {

                    $found = false;

                    if ($result = static::getOneFromAll(array('url' => $url))) {
                        $event->setResponse($result);
                        $found = true;
                    }

                    if (!$found) {
                        if ($result = static::getOneFromAll(array('canonical' => $url))) {
                            $event->setResponse($result);
                            $found = true;
                        }
                    }
                }
            });
        }

        /**
         * Set the owner of this entity to a particular user
         *
         * @param User|string $owner A user (stored as its record id) or a record id. The public id of a user is
         *                           still accepted and stored as the user's record id (deprecated); anything else is stored as given.
         * @return bool True when a User object was given; false for a record id or any other value, which is stored
         *              all the same
         */

        function setOwner($owner)
        {
            if ($owner instanceof \Idno\Entities\User) {
                $this->owner = $owner->getID();

                return true;
            } else {
                $this->owner = self::recordIdOfPublicId($owner, [\Idno\Entities\User::class]) ?? $owner;
            }

            return false;
        }

        private static bool $publicIdDeprecationLogged = false;

        /**
         * The record id of the record of one of the classes that has the public id, for code that still names a record by it (setOwner(),
         * setAccess(), AccessGroup::addMember()); null when the value is no public id or names no record of those classes: it is never guessed.
         * Logs one deprecation line a process when it converts. It is for values code supplies, never a request's.
         *
         * @param mixed $value A public id (text with a `/` in it), as older code stored it
         * @param array<int, class-string> $classes The record must be an instance of one of these classes, or the value finds nothing
         * @return string|null The record id, or null when the value is no public id or names no record of those classes
         */
        static function recordIdOfPublicId($value, array $classes)
        {
            if (!is_string($value) || $value === '' || !str_contains($value, '/') || strlen($value) > 2048) {
                return null;
            }
            $record = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findByUuid('entities', $value);
            $class = is_array($record) ? ($record['entity_subtype'] ?? null) : null;
            $id = is_array($record) ? ($record['_id'] ?? null) : null;
            if (!is_string($class) || !is_string($id) || $id === '' || !class_exists($class)) {
                return null;
            }
            foreach ($classes as $expected) {
                if (is_a($class, $expected, true)) {
                    if (!self::$publicIdDeprecationLogged) {
                        self::$publicIdDeprecationLogged = true;
                        \Idno\Core\Idno::site()->logging()->warning('Deprecated: a record\'s public id was given where its record id belongs (setOwner(), setAccess(), AccessGroup::addMember()); pass getID().');
                    }

                    return $id;
                }
            }

            return null;
        }

        /**
         * Return the public id of this entity, or false when it has no record id yet.
         *
         * @return string|false The public id, or false when the entity has no record id yet
         * @deprecated Use Entity::getID() if you want a canonical ID of an entity
         */

        function getUUID()
        {
            static $logged = false;
            if (!$logged) {
                $logged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: Entity::getUUID() is deprecated; compare records by getID(), and use publicId() only to print the id other sites hold.');
            }
            $publicId = $this->publicId();

            return $publicId === '' ? false : $publicId;
        }

        /**
         * The id this record publishes: the value stored with it when it was made, which ActivityPub, feeds and JSON pages
         * hold for it and which never changes with the address the site is served at. A record that was not given one yet
         * has the id it would be given (the site's address, `view/` and its `_id`); an empty string when it has no `_id`.
         *
         * Whatever the site sends out reads this, and nothing else does.
         *
         * @return string The public id, or an empty string when the entity has no `_id`
         */
        public function publicId(): string
        {
            $stored = $this->attributes['uuid'] ?? '';
            if (is_string($stored) && $stored !== '') {
                return $stored;
            }
            if (!empty($this->_id)) {
                return \Idno\Identity\PublicIds::mint(\Idno\Core\Idno::site()->config()->url, (string) $this->_id);
            }

            return '';
        }

        /**
         * Whether a stored reference (an owner, a member of an access group, an access value) names this record: it is this record's `_id`, exactly as
         * written. Anything else names nothing: not the public id (the address other servers hold), not text, not the empty string.
         *
         * @param mixed $value The stored reference to test
         * @return bool True when the value is exactly this record's `_id`
         */
        function refersTo($value): bool
        {
            if (!is_string($value) || $value === '') {
                return false;
            }
            $id = $this->getID();

            return is_string($id) && $id !== '' && $value === $id;
        }

        /**
         * Count the number of objects of this class that we're allowed to see
         *
         * @param array $search List of filter terms (default: none)
         * @return int How many matching objects the current user may see
         */
        static function count($search = array()): int
        {
            return \Idno\Core\Idno::site()->db()->countObjects(get_called_class(), $search);
        }

        /**
         * Count the number of objects of any class that we're allowed to see
         *
         * @param array $search List of filter terms (default: none)
         * @return int How many matching objects of any class the current user may see
         */
        static function countFromAll($search = array()): int
        {
            return static::countFromX('', $search);
        }

        /**
         * Count the number of objects of any specified class(es) that we're allowed to see
         *
         * @param array|string $class Class(es) to search (blank for all)
         * @param array $search List of filter terms (default: none)
         * @return int How many matching objects of the given classes the current user may see
         */
        static function countFromX($class, $search = array()): int
        {
            return \Idno\Core\Idno::site()->db()->countObjects($class, $search);
        }

        /**
         * Retrieve a single record of the calling class with certain
         * characteristics, using the database getObjects call.
         * Only records the current user may read are found.
         *
         * @param array $search List of filter terms (default: none)
         * @param array $fields List of fields to return (default: all)
         * @return Entity|false The first match, or false when nothing matches
         */

        static function getOne($search = array(), $fields = array())
        {
            if ($records = static::get($search, $fields, 1)) {
                foreach ($records as $record)
                    return $record;
            }

            return false;
        }

        /**
         * Simple method to get objects of this class in reverse
         * chronological order, using the database getObjects call.
         *
         * @param array $search List of filter terms (default: none)
         * @param array $fields List of fields to return (default: all)
         * @param int $limit Number of items to return (default: 10)
         * @param int $offset Number of items to skip (default: 0)
         * @return array The matching entities, newest first; empty when nothing matches
         */

        static function get($search = array(), $fields = array(), $limit = 10, $offset = 0)
        {
            return \Idno\Core\Idno::site()->db()->getObjects(get_called_class(), $search, $fields, $limit, $offset, static::$retrieve_collection);
        }

        /**
         * Retrieve an entity when you do not know which kind of identifier you have. It tries, in order, the
         * record id, an address of this site, a slug, and a short URL, and returns the first match.
         * @param string $identifier A record id, address, slug or short URL
         * @return Entity|false False when none of them names a record the current user may read
         */
        static function getByX($identifier)
        {

            $object = null;

            if (empty($object)) {
                $object = static::getByID($identifier);
            }

            if (empty($object) && is_string($identifier) && str_contains($identifier, '/')) {
                $object = static::getByAddress($identifier);
            }

            if (empty($object)) {
                $object = static::getBySlug($identifier);
            }

            if (empty($object)) {
                $object = static::getByShortURL($identifier);
            }

            return $object;
        }

        /**
         * Retrieve a single record by its database ID
         * @param string $id The record id; anything that is not a non-empty string finds nothing
         * @return Entity|false False when there is no such record, or the current user may not read it
         */

        static function getByID($id)
        {
            // Request input reaches this finder: a value that is not text (a list, a map of operators) finds nothing
            if (!is_string($id) || $id === '') {
                return false;
            }
            try {
                return static::getOneFromAll(array('_id' => \Idno\Core\Idno::site()->db()->processID($id)));
            } catch (\Exception $e) {
                return false; //\Idno\Core\Idno::site()->currentPage()->noContent();
            }
        }

        /**
         * Retrieve a single record with certain characteristics, using
         * the database getObjects call.
         *
         * @param array $search List of filter terms (default: none)
         * @param array $fields List of fields to return (default: all)
         * @return Entity|false The first match of any class, or false when nothing matches
         */

        static function getOneFromAll($search = array(), $fields = array())
        {
            if ($records = static::getFromAll($search, $fields, 1)) {
                foreach ($records as $record)
                    return $record;
            }
            return false;
        }

        /**
         * Simple method to get objects of ANY class in reverse
         * chronological order, using the database getObjects call.
         *
         * @param array $search List of filter terms (default: none)
         * @param array $fields List of fields to return (default: all)
         * @param int $limit Number of items to return (default: 10)
         * @param int $offset Number of items to skip (default: 0)
         * @return array The matching entities, newest first
         */
        static function getFromAll($search = array(), $fields = array(), $limit = 10, $offset = 0)
        {
            $result = static::getFromX('', $search, $fields, $limit, $offset);

            return $result;
        }

        /**
         * Simple method to get objects of a specified class or classes
         * in reverse chronological order, using the database getObjects call.
         *
         * @param string|array $class Class name(s) to check in (blank string, null or false for all)
         * @param array $search List of filter terms (default: none)
         * @param array $fields List of fields to return (default: all)
         * @param int $limit Number of items to return (default: 10)
         * @param int $offset Number of items to skip (default: 0)
         * @param array $readGroups Which ACL groups should we check? (default: everything the user can see)
         * @return array The matching entities, newest first
         */
        static function getFromX($class, $search = array(), $fields = array(), $limit = 10, $offset = 0, $readGroups = [])
        {
            $result = \Idno\Core\Idno::site()->db()->getObjects($class, $search, $fields, $limit, $offset, static::$retrieve_collection, $readGroups);
            if (is_array($result)) $result = array_filter($result);

            return $result;
        }

        /**
         * Meant to turn the public id of an entity on another server into a local Entity. It is not
         * implemented, and always returns false.
         * @param string $uuid The entity's public id on the other server
         * @return false Always false
         */
        static function getRemote($uuid)
        {
            return false; // TODO: make this useful by parsing external mf2 and returning an appropriate entity object
        }

        /**
         * Retrieve a single record by a value a plugin stored: its record id, the public id it was published with, or an address the site gave it.
         *
         * @deprecated Records are known by their record id: use Entity::getByID(). An address becomes a record through `RecordResolver`.
         * @param string $uuid A record id, a public id or an address
         * @param bool $cached Retrieve a cached version if one exists.
         * @return bool|Entity The entity, or false when there is none the current user may read
         */

        static function getByUUID($uuid, $cached = true)
        {
            if (!is_string($uuid) || $uuid === '') {
                return false;
            }
            static $logged = false;
            if (!$logged) {
                $logged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: Entity::getByUUID() is deprecated; use Entity::getByID(), and RecordResolver for an address.');
            }
            // A value with no slash is a record id (an address has one)
            if (strpos($uuid, '/') === false) {
                return static::getByIdCached($uuid, $cached);
            }
            if ($cached && !empty(self::$entity_cache[$uuid]) && self::$entity_cache[$uuid] instanceof static) {
                return self::$entity_cache[$uuid];
            }
            $return = static::getByAddress($uuid);
            if ($return instanceof static) {
                self::$entity_cache[$uuid] = $return;

                return $return;
            }

            return false;
        }

        /**
         * Retrieve the record an address names: a public id it was published with (from whatever address the site had then), a link of this site, a profile
         * or a post's short link. The resolver decides which record that is, and the record is then loaded by its id, so one the current user may not read
         * is not found. A value that is not a non-empty string names nothing.
         *
         * @param mixed $address The address to look up; anything but a non-empty string finds nothing
         * @return bool|Entity The entity, or false when the address names no record the current user may read
         */
        protected static function getByAddress($address)
        {
            if (!is_string($address) || $address === '') {
                return false;
            }
            $named = \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class)->resolve($address);
            if ($named === null || $named->kind !== \Idno\Identity\ResolvedRecord::ENTITY) {
                return false;
            }
            $found = self::getByID($named->id);

            return $found instanceof static ? $found : false;
        }

        /**
         * Retrieve a record of this class by its record id, remembering it for the rest of the request: the lookups that name the signed-in member by id
         * (the permission checks run for every page) find it without asking the store again. A record of another class is not found.
         *
         * @param string $id The record id
         * @param bool $cached Retrieve a remembered version if there is one.
         * @return bool|Entity The entity, or false when there is none of this class the current user may read
         */
        static function getByIdCached($id, $cached = true)
        {
            if (!is_string($id) || $id === '') {
                return false;
            }
            if ($cached && !empty(self::$entity_cache[$id]) && self::$entity_cache[$id] instanceof static) {
                return self::$entity_cache[$id];
            }
            $found = static::getByID($id);
            if ($found instanceof static) {
                self::$entity_cache[$id] = $found;

                return $found;
            }

            return false;
        }

        /**
         * Remembers a record that was just loaded by its id (the session's member), so that the lookups of the rest of the request that name it by
         * id (getByIdCached()) find it without asking the store again.
         *
         * @param Entity $entity The record to remember
         */
        static function rememberById(Entity $entity): void
        {
            $id = $entity->getID();
            if (is_string($id) && $id !== '') {
                self::$entity_cache[$id] = $entity;
            }
        }

        /**
         * Attempt to retrieve an entity by its address (not the same as UUID).
         * An address of this site (see isLocalAddress()) is given to the record resolver, which says which record it names (a permalink, `/view/<id>`, a short
         * link, a member's profile or actor address, whatever address the site had when the record was published); the record is then loaded by its id, so a
         * record the current user may not read is not found. The event `object/getbyurl` is then triggered, with the record found as its response, to allow
         * for extension: the core's listener looks for a record whose `url` or `canonical` field is the address.
         * Important, this is not always going to be 100%, since urls are not guaranteed unique for all time in the database, although they almost
         * always are, they don't have the same guarantees as UUIDs or IDs.
         * @param string $url The address of the entity
         * @param bool $cached Use the version remembered for this address earlier in the request, if there is one
         * @return \Idno\Common\Entity|false False for an address that is not this site's and that no listener of the event claims
         */
        static function getByURL($url, $cached = true)
        {
            if (!is_string($url) || $url === '') {
                return false;
            }
            if (isset(self::$entity_cache[$url]) && $cached) return self::$entity_cache[$url];

            $resolver = \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class);
            if (!$resolver->isLocalAddress($url)) {
                return false;
            }

            $named = $resolver->resolve($url);
            $entity = $named !== null && $named->kind === \Idno\Identity\ResolvedRecord::ENTITY ? self::getByID($named->id) : false;

            $return = \Idno\Core\Idno::site()->events()->triggerEvent('object/getbyurl', [
                'url' => $url
            ], $entity ?: false);

            if (!empty($return)) {
                self::$entity_cache[$url] = $return;
            }

            return $return;
        }

        /**
         * Empty the entity cache (a long-running process, the queue's worker, does this between events)
         */
        static function clearEntityCache()
        {
            self::$entity_cache = [];
        }

        /**
         * Invalidate the cache for a particular entity
         * @param string $uuid The record id or address the entity was remembered by
         */
        static function invalidateCache($uuid)
        {
            if (is_string($uuid) && isset(self::$entity_cache[$uuid])) unset(self::$entity_cache[$uuid]);
            if (is_string($uuid)) unset(self::$entity_cache['!' . $uuid]);
        }

        /**
         * Determines whether the given address is one of this site's: on its address, or one it was served at before (the setting `previous_addresses`), in
         * either scheme and under the path the site is served from. It says nothing about whether the site has anything there.
         *
         * @param mixed $address The address to test; anything but a non-empty string is not local
         * @return bool True when the address is one of this site's
         */
        static function isLocalAddress($address)
        {
            if (empty($address) || !is_string($address)) {
                return false;
            }

            return \Idno\Core\Idno::container()->get(\Idno\Identity\RecordResolver::class)->isLocalAddress($address);
        }

        /**
         * @deprecated Use Entity::isLocalAddress(), which takes an address and compares it with all the site's addresses.
         * @param mixed $uuid The address to test
         * @return bool True when it is one of this site's addresses
         */
        static function isLocalUUID($uuid)
        {
            static $logged = false;
            if (!$logged) {
                $logged = true;
                \Idno\Core\Idno::site()->logging()->warning('Deprecated: Entity::isLocalUUID() is deprecated; use Entity::isLocalAddress().');
            }

            return self::isLocalAddress($uuid);
        }

        /**
         * Retrieves the category name of the content type associated with this class
         *
         * @return string The category name, or an empty string when no content type claims this class
         */
        function getContentTypeCategoryTitle()
        {
            if ($contentType = $this->getContentType()) {
                return $contentType->getCategoryTitle();
            }

            return '';
        }

        /**
         * Retrieves the name of the content type associated with this class
         *
         * @return string The content type's name, or an empty string when no content type claims this class
         */
        function getContentTypeTitle()
        {
            if ($contentType = $this->getContentType()) {
                return $contentType->getTitle();
            }

            return '';
        }

        /**
         * Retrieves the content type object associated with this class;
         * @return bool|ContentType The content type, or false when none claims this class
         */
        function getContentType()
        {
            return \Idno\Common\ContentType::getContentTypeObjectFromClass($this->getClass());
        }

        /**
         * Retrieves a URL-friendly name of the content type associated with this clas
         *
         * @return string The category name as a slug, or an empty string when no content type claims this class
         */
        function getContentTypeCategorySlug()
        {
            if ($contentType = $this->getContentType()) {
                return $contentType->getCategoryTitleSlug();
            }

            return '';
        }

        /**
         * Reads an attribute as a property: `$entity->title`. An attribute that was never set reads as null
         * (and is then created as null, so it appears in the attribute list). Returns by reference, so
         * `$entity->tags[] = 'x'` changes the stored list.
         *
         * @param string $name The attribute's name
         * @return mixed The attribute's value, by reference
         */

        function &__get($name)
        {
            if (!isset($this->attributes[$name])) {
                $this->attributes[$name] = null;
            }

            return $this->attributes[$name];

        }

        /**
         * Writes an attribute as a property: `$entity->title = 'Hello'`. The value is kept in memory until
         * save() stores it.
         *
         * @param string $name  The attribute's name
         * @param mixed  $value The value to keep
         */

        function __set($name, $value)
        {
            $this->attributes[$name] = $value;
        }

        /**
         * Lets `isset()` and `empty()` work on attributes. An attribute holding an empty value (an empty
         * string, 0, an empty list) counts as not set.
         *
         * @param string $name The attribute's name
         * @return bool True when the attribute holds a non-empty value
         */

        function __isset($name)
        {
            if (!empty($this->attributes[$name])) return true;

            return false;
        }

        /**
         * Return the user that owns this entity
         *
         * @return \Idno\Entities\User|false False when the entity has no owner or the owner cannot be loaded
         */

        function getOwner()
        {
            if (!empty($this->owner)) {
                return \Idno\Core\db()->getObject($this->owner);
            }

            return false;
        }

        /**
         * Set the title of this entity
         * @param string $title The new title
         */

        function setTitle($title)
        {
            $this->title = $title;
        }

        /**
         * Retrieve the title of this entity. A title stored as a list is joined with spaces. An entity with no
         * title is called by its class and record id, such as `IdnoPlugins\Text\Entry 5f3c...`. Content types
         * override this to build a title from their own fields.
         *
         * @return string The title
         */

        function getTitle()
        {
            if (!empty($this->title)) {
                if (is_array($this->title)) {
                    $this->title = trim(implode(' ', $this->title));
                }

                return $this->title;
            }

            return get_class($this) . ' ' . $this->_id;
        }

        /**
         * The title of this entity as a visitor who is not signed in reads it. This is the
         * title for everything that leaves the request at hand: the entity's address (its slug),
         * the title that is stored (which search looks in), and whatever is sent to other
         * servers, all of which are put together while the owner is signed in. The same as
         * getTitle() unless an entity's title depends on who reads it.
         *
         * @return string The title as a signed-out visitor reads it
         */
        function getPublicTitle()
        {
            return $this->getTitle();
        }

        /**
         * The time the page of this entity last changed for a viewer: its last save, or later where what the page shows changes with time and not
         * with a save (a check-in, when the protection of its location ends). A permalink's `Last-Modified` and its answers to a conditional
         * request are this time.
         *
         * @return int Seconds since the epoch, 0 when the entity has never been updated
         */
        function lastChangedAt(): int
        {
            $updated = $this->updated;

            return is_numeric($updated) ? (int) $updated : 0;
        }

        /**
         * Where this entity is, as far as a viewer may be told. An entity that keeps its
         * location from some viewers (a check-in, for a while) overrides this method, and only
         * this one: every form of an entity that gives a position, a place name or an address
         * (templates, feeds, JSON, KML, Markdown, ActivityPub) reads them here and never from
         * the stored fields.
         *
         * @param  \Idno\Entities\User|null $viewer A member, or null for a visitor who is not signed
         *                                           in, which is also what any other server is
         * @return array 'precise' (false when the viewer is given less than is stored),
         *               'latitude', 'longitude', 'placename' and 'address'; a part the viewer
         *               may not be told, or that the entity does not have, is empty
         */
        function locationFor($viewer = null): array
        {
            return [
                'precise'   => true,
                'latitude'  => $this->lat,
                'longitude' => $this->long,
                'placename' => $this->placename,
                'address'   => $this->address,
            ];
        }

        /**
         * Where this entity is, as far as whoever is signed in for this request may be told
         *
         * @return array As locationFor()
         */
        function location(): array
        {
            $session = \Idno\Core\Idno::site()->session();
            $viewer  = $session ? $session->currentUser() : null;

            return $this->locationFor($viewer instanceof \Idno\Entities\User ? $viewer : null);
        }

        /**
         * Where this entity is, as far as a visitor who is not signed in may be told: what to
         * give other servers, whoever is signed in.
         *
         * @return array As locationFor()
         */
        function publicLocation(): array
        {
            return $this->locationFor(null);
        }

        /**
         * Return the created timestamp of the entity.
         * @return int|null Seconds since the epoch; null when the entity has not been saved
         */
        function getCreatedTime()
        {
            return $this->created;
        }

        /**
         * Return the time the entity was created, as the date a reader sees it published.
         * @return string An RFC 3339 date, such as `2026-12-18T10:30:00+00:00`
         */
        function getPublishedTime()
        {
            return date(\DateTime::RFC3339, $this->created);
        }

        /**
         * Return the time the entity was last changed, but only when that is later than its creation.
         * @return string|null An RFC 3339 date, or null when the entity has not changed since it was created
         */
        function getUpdatedTime()
        {
            $updated = null;
            if ($this->created < $this->updated) {
                $updated = date(\DateTime::RFC3339, $this->updated);
            }
            return $updated;
        }

        /**
         * @deprecated Notifications have been removed. Equivalent to getTitle() with getShortDescription() fallback.
         * @return string The title, else the short description, else an empty string
         */
        function getNotificationTitle()
        {
            if ($title = $this->getTitle()) {
                return $title;
            }
            if ($description = $this->getShortDescription()) {
                return $description;
            }

            return '';
        }

        /**
         * Publishes this entity: saves it, either creating a new record or overwriting the existing one, and
         * then syndicates it. The `publish` event fires before the save and `published` after the syndication.
         * An entity whose publish status is not "published" (a draft) is saved but is not syndicated and
         * does not fire `published`.
         *
         * @return bool True when it was saved as published; false when the save was refused or it is not published
         */
        function publish()
        {
            \Idno\Core\Idno::site()->events()->triggerEvent('publish', ['object' => &$this]);
            if ($this->save() && ($this->getPublishStatus() == 'published')) {
                $this->syndicate();
                \Idno\Core\Idno::site()->events()->triggerEvent('published', ['object' => &$this]);

                return true;
            }

            return false;
        }

        /**
         * Saves this entity as a draft without publishing or syndicating.
         * Sets publish_status to 'draft' and persists to the database.
         *
         * @return bool True if the draft was saved successfully
         */
        function saveAsDraft()
        {
            $this->setPublishStatus('draft');
            if ($this->save()) {
                return true;
            }

            return false;
        }

        /**
         * Set the published status of this object, for use with searches.
         * @param string $status The status, default "published". Other values may be "draft" or "scheduled".
         */
        public function setPublishStatus($status = 'published')
        {
            $status = trim($status);
            $this->publish_status = $status;
        }

        /**
         * Return the publish status of this object.
         *
         * @return string|null The publish status, such as 'published' or 'draft'; null or empty when none was set
         */
        public function getPublishStatus()
        {
            return $this->publish_status;
        }

        /**
         * Whether a change to this entity (its deletion, say) is announced to the sites its text links
         * to: it is public and published. A draft was never published, so those sites never heard of its
         * address, and a webmention would tell them an address the site has not made public. A post
         * turned back into a draft is not published either: its address already answers as missing to
         * everyone but its owner, and nothing records that it was once published.
         *
         * @return bool True when a change to the entity is announced to the sites it links to
         */
        public function announcesMentions()
        {
            $status = $this->getPublishStatus();

            return $this->getAccess() == 'PUBLIC' && (empty($status) || $status == 'published');
        }

        /// Publish status of a post the moderators took down
        const MODERATION_REMOVED = 'removed';

        /// Publish status of a post hidden because its author was banned with everything they posted
        const MODERATION_HIDDEN = 'hidden';

        /// Put back from a takedown and not saved since (kept in memory only: it is not a stored field)
        private $restoredNotSaved = false;

        /// moderate() or unmoderate() changed this object and it was not saved since: the only way a save writes the moderation fields it holds over the stored ones
        private $moderationChangedNotSaved = false;

        /**
         * Have the moderators taken this entity down? It is then hidden like any unpublished entity (see isHiddenByPublishStatus()), its author can no
         * longer edit or delete it (see canEdit() and delete()), and saving it cannot change its publish status.
         *
         * @return bool True when the moderators have taken the entity down
         */
        public function isModerated()
        {
            return in_array($this->moderation_status, [self::MODERATION_REMOVED, self::MODERATION_HIDDEN], true);
        }

        /**
         * Why this entity is taken down: MODERATION_REMOVED, MODERATION_HIDDEN, or an empty string when it is not.
         *
         * @return string MODERATION_REMOVED or MODERATION_HIDDEN, or an empty string when the entity is not taken down
         */
        public function getModerationStatus()
        {
            return $this->isModerated() ? $this->moderation_status : '';
        }

        /**
         * Take this entity down. The publish status it had is kept for unmoderate(); taking it down again keeps the status from before the first time.
         * The caller saves the entity (with $overrideAccess, or as an administrator who is not its author).
         *
         * @param string $status MODERATION_REMOVED or MODERATION_HIDDEN
         */
        public function moderate($status = self::MODERATION_REMOVED)
        {
            if (!in_array($status, [self::MODERATION_REMOVED, self::MODERATION_HIDDEN], true)) {
                throw new \InvalidArgumentException('Unknown moderation status.');
            }
            if (!$this->isModerated()) {
                $prior = $this->getPublishStatus();
                // (a status that is itself a takedown is never the one to go back to)
                $this->moderation_prior_status = empty($prior) || in_array($prior, [self::MODERATION_REMOVED, self::MODERATION_HIDDEN], true) ? 'published' : $prior;
            }
            $this->moderation_status = $status;
            $this->publish_status = $status;
            $this->moderationChangedNotSaved = true;
        }

        /**
         * Undo moderate(): the entity gets the publish status it had. Its access was never changed. The caller saves it.
         */
        public function unmoderate()
        {
            if (!$this->isModerated()) {
                return;
            }
            $prior = $this->moderation_prior_status;
            $this->moderation_status = '';
            $this->moderation_prior_status = '';
            $this->publish_status = empty($prior) ? 'published' : $prior;
            $this->restoredNotSaved = true;
            $this->moderationChangedNotSaved = true;
        }

        /**
         * Was this entity put back from a takedown (unmoderate()) and not saved since? The save that stores the restoration reports it once, so a listener
         * of that save (ActivityPub's Update) can leave it to the restoration's own announcement.
         *
         * @return bool True the first time it is asked after a restoration that was not saved yet, false after that
         */
        public function takeRestoredNotSaved()
        {
            $restored = $this->restoredNotSaved;
            $this->restoredNotSaved = false;

            return $restored;
        }

        /**
         * Is this entity unpublished (a draft, for example) and so hidden from a given user?
         * An entity whose publish status is set and is not "published" can only be seen by its
         * owner and by site admins, whatever its access setting. An entity with no publish
         * status counts as published.
         *
         * @param string $user_id The record id of the user to check (default: the currently logged-in user)
         * @return bool True if the user must not see this entity because it is unpublished
         */
        public function isHiddenByPublishStatus($user_id = '')
        {
            $status = $this->getPublishStatus();
            if (empty($status) || $status == 'published') return false;

            $session = \Idno\Core\Idno::site()->session();
            $current_user_id = $session ? $session->currentUserId() : false;
            if (empty($user_id)) {
                $user_id = $current_user_id;
            }
            if (empty($user_id)) return true;

            if ((string) $this->getOwnerID() === (string) $user_id) return false;

            if ($user_id == $current_user_id) {
                return !$session->isAdmin();
            }
            if ($user = User::getByIdCached($user_id)) {
                if ($user->isAdmin()) return false;
            }

            return true;
        }

        /**
         * Return whether this object is in your ACLs: it is public, it is site-wide and you are signed in,
         * you own it, or its access group has you as a member (and the `canRead` event does not refuse).
         * @param string $user_id The record id of the user to check (default: the currently logged-in user)
         * @return bool True if this object is in your ACLs, false if not (and by deduction, you're seeing this because you're an admin)
         */
        public function inACL($user_id = '')
        {
            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
            }
            $access = $this->getAccess();

            if ($access == 'PUBLIC') return true;
            if ($access == 'SITE' && \Idno\Core\Idno::site()->session()->isLoggedIn()) return true;
            if ((string) $user_id !== '' && (string) $this->getOwnerID() === (string) $user_id) return true;
            if ($access instanceof \Idno\Entities\AccessGroup) {

                // If the user is a regular member of the access group
                if ($access->isMember($user_id)) {
                    return \Idno\Core\Idno::site()->events()->triggerEvent('canRead', array('object' => $this, 'user_id' => $user_id, 'access_group' => $access));
                }

                // If the user is an ADMIN member of the access group
                if ($access->isMember($user_id, 'admin')) {
                    return \Idno\Core\Idno::site()->events()->triggerEvent('canRead', array('object' => $this, 'user_id' => $user_id, 'access_group' => $access));
                }
            }

            return false;
        }

        /**
         * Saves this entity, either creating a new record or overwriting the existing one.
         *
         * A new entity gets the signed-in member as its owner if it has none, a slug made from its title, a
         * `created` time, and the publish status "published" unless one is set. Every save sets `updated`.
         * Members are always public. An entity the moderators took down stays down whatever is set here.
         * The `save` event runs first and a listener can stop the save by returning a false value. After a
         * new record is written the `saved` event fires, and after an existing one is overwritten the
         * `updated` event fires.
         *
         * A save is refused, returning false, when you may not edit the entity (see canEdit()), when a
         * listener of `save` refuses, when the store fails, or when the files attached to a post cannot be
         * linked to it and the post is not public (a new record is then removed again).
         *
         * @param bool $overrideAccess Set this to true to avoid checking write permissions before saving
         *                             (queue events, followers and other work with no signed-in member)
         * @return string|false The record id, or false when nothing was saved
         */

        function save($overrideAccess = false)
        {

            // Adding this entity's owner (if we don't know already)

            $owner_id = $this->getOwnerID();
            if (\Idno\Core\Idno::site()->session()->isLoggedIn() && empty($owner_id)) {
                $this->setOwner(\Idno\Core\Idno::site()->session()->currentUser());
            }

            // If you're not allowed to edit this entity, you shouldn't be able to save it
            if (!$overrideAccess && !$this->canEdit()) return false;

            // What is stored now, before this save: whether everybody could read it then is told to the listeners of `updated`
            $stored = (!empty($this->_id) && !($this instanceof User)) ? \Idno\Core\Idno::site()->db()->getRecord($this->_id) : null;
            $wasPublic = is_array($stored)
                ? (($stored['access'] ?? '') === 'PUBLIC' && in_array($stored['publish_status'] ?? 'published', ['', 'published'], true))
                : null;

            // A copy read before the moderators took this down (or put it back) must not undo them: what is stored wins, unless this very object was
            // taken down or put back by moderate() or unmoderate()
            if (!$this->keepStoredModeration($overrideAccess, is_array($stored) ? $stored : null)) return false;

            // An entity the moderators have taken down stays hidden whatever a form, a request or a plugin set
            if ($this->isModerated()) {
                $this->publish_status = $this->moderation_status;
            }

            $this->storeReferencesAsIds();

            // Automatically add a slug (if one isn't set and this is a new entity)

            if (!$this->getSlug() && empty($this->_id)) {
                // The address is read by everybody, so it is made from the title everybody may read
                if (!($title = $this->getPublicTitle())) {
                    if (!($title = $this->getDescription())) {
                        $title = md5(mt_rand() . microtime(true));
                    }
                }
                //\Idno\Core\Idno::site()->logging()->debug("Setting resilient slug");
                $this->setSlugResilient($title);
                //\Idno\Core\Idno::site()->logging()->debug("Set resilient slug");
            } else {
                //\Idno\Core\Idno::site()->logging()->debug("Had slug: " . $this->getSlug());
            }

            // Force users to be public
            if ($this instanceof User) {
                $this->access = 'PUBLIC';
            }

            // If this post has hashtags, save them separately for later retrieval
            if ($tags = $this->getTags()) {
                $this->hashtags = $tags;
            }

            // Adding when this entity was created (if it's new) & updated
            $now = time();
            if (empty($this->created)) {
                $this->created = $now;
            }
            $this->updated = $now;

            // Set published status if not already set
            if (empty($this->publish_status)) {
                $this->setPublishStatus('published');
            }

            // Save it to the database

            if (\Idno\Core\Idno::site()->events()->triggerEvent('save', array('object' => $this))) { // dispatch('save', $event)->response()) {
                // A stored post's files are linked to it before it is written: a file the link failed for is served as one that names no post, to anyone, so a
                // post that is not public is not written (a new one is linked once it has an id, below)
                if (!empty($this->_id) && !$this->linkAttachedFiles() && !$this->showsItsFilesToEveryone()) {
                    $this->refuseForItsFiles();

                    return false;
                }
                $result = \Idno\Core\Idno::site()->db()->saveObject($this);
            } else {
                $result = false;
            }
            if (!empty($result)) {
                if (empty($this->_id)) {
                    $this->_id = $result;
                    $this->uuid = $this->publicId();
                    \Idno\Core\Idno::site()->db()->saveObject($this);
                    if (!$this->linkAttachedFiles() && !$this->showsItsFilesToEveryone()) {
                        // (the post is taken back: nobody has seen it, and its files would be served to anyone)
                        \Idno\Core\db()->deleteRecord($this->_id, $this->collection);
                        self::invalidateCache($this->_id);
                        $this->refuseForItsFiles();
                        $this->_id  = null;
                        $this->uuid = null;

                        return false;
                    }
                    \Idno\Core\Idno::site()->events()->triggerEvent('saved', ['object' => $this]);
                } else {
                    // `annotations_only`: the save changed nothing but the annotations (see saveAnnotations()): the listeners that tell other servers
                    // about the post's content have nothing to tell
                    // `was_public`: whether the stored post was published and readable by everybody before this save (null when that is not known):
                    // a listener can tell a post that has just become public, or has just stopped being so, from one that was edited
                    // `local_only`: the save changed nothing but what the site keeps for itself (see saveLocalChange()): as for annotations_only,
                    // the listeners that tell other servers about the post's content have nothing to tell
                    \Idno\Core\Idno::site()->events()->triggerEvent('updated', ['object' => $this, 'annotations_only' => $this->annotationsOnlySave, 'local_only' => $this->localOnlySave, 'was_public' => $wasPublic]);
                }

                $this->moderationChangedNotSaved = false;
                self::invalidateCache($this->uuid);
                self::invalidateCache($this->_id);
                return $this->_id;
            } else {
                return false;
            }
        }

        /**
         * The stored takedown of an entity that already exists wins over this copy's, unless moderate() or unmoderate() changed this copy (the read is
         * one cheap row, and only for a record that exists). A save that is not given access over a takedown is refused for anyone who could not change
         * it (see canEdit()).
         *
         * @param  bool $overrideAccess True when the save skips the permission checks (see save())
         * @param  array|null $stored The record as stored now, or null when there is none to compare with
         * @return bool False if the save must not go on
         */
        private function keepStoredModeration($overrideAccess, ?array $stored)
        {
            if ($this->moderationChangedNotSaved || $this instanceof User || empty($this->_id) || $stored === null) {
                return true;
            }
            $status = $stored['moderation_status'] ?? '';
            $moderated = in_array($status, [self::MODERATION_REMOVED, self::MODERATION_HIDDEN], true);
            if (!$moderated && !$this->isModerated()) {
                return true;
            }
            if ($moderated && !$overrideAccess) {
                $session = \Idno\Core\Idno::site()->session();
                if (!$session->isAdmin() || (string) $this->getOwnerID() === (string) $session->currentUserId()) {
                    return false;
                }
            }
            foreach (['moderation_status', 'moderation_prior_status'] as $field) {
                $this->$field = $stored[$field] ?? '';
            }
            $this->publish_status = $moderated ? $status : ($stored['publish_status'] ?? 'published');

            return true;
        }

        /**
         * What a record saved before references were record ids holds as its owner and access (the public id of a member or a group) is stored as the
         * record id when it names that record, whoever saves it: it is the same record, so an administrator editing a member's post does not become its owner.
         * A value that names no member or group is left as it is.
         */
        private function storeReferencesAsIds()
        {
            if ($this instanceof User) {
                return;
            }
            $owner = $this->attributes['owner'] ?? null;
            if (is_string($owner) && str_contains($owner, '/')) {
                $id = $this->recordIdQuietly($owner, [\Idno\Entities\User::class]);
                if ($id !== null) {
                    $this->attributes['owner'] = $id;
                }
            }
            $access = $this->attributes['access'] ?? null;
            if (is_string($access) && str_contains($access, '/')) {
                $id = $this->recordIdQuietly($access, [\Idno\Entities\User::class, \Idno\Entities\AccessGroup::class]);
                if ($id !== null) {
                    $this->attributes['access'] = $id;
                }
            }
        }

        /**
         * recordIdOfPublicId() for a value the record already holds: no deprecation line.
         *
         * @param mixed $value A public id, as older code stored it
         * @param array<int, class-string> $classes The record must be an instance of one of these classes
         * @return string|null The record id, or null when the value names no such record
         */
        private function recordIdQuietly($value, array $classes)
        {
            $logged = self::$publicIdDeprecationLogged;
            self::$publicIdDeprecationLogged = true;
            try {
                return self::recordIdOfPublicId($value, $classes);
            } finally {
                self::$publicIdDeprecationLogged = $logged;
            }
        }

        /**
         * Saves a change that only added, updated or removed annotations (a like, a reply, a webmention): the `updated` event it fires says so
         * (`annotations_only`), and the listeners that tell other servers about the post's content (federation, the sync to a PDS) do nothing for it. The
         * flag lasts for this one save.
         *
         * @param bool $overrideAccess As save()
         * @return mixed What save() returns
         */
        function saveAnnotations($overrideAccess = true)
        {
            $this->annotationsOnlySave = true;
            try {
                return $this->save($overrideAccess);
            } finally {
                $this->annotationsOnlySave = false;
            }
        }

        /**
         * Saves a change to what the site keeps for itself and other servers are never sent (the preview of a page the post links to, say): the
         * `updated` event it fires says so (`local_only`), and the listeners that tell other servers about the post's content (federation, the sync to
         * a PDS) do nothing for it. The flag lasts for this one save. A change to anything a post sends out is saved with save().
         *
         * @param bool $overrideAccess As save()
         * @return mixed What save() returns
         */
        function saveLocalChange($overrideAccess = false)
        {
            $this->localOnlySave = true;
            try {
                return $this->save($overrideAccess);
            } finally {
                $this->localOnlySave = false;
            }
        }

        /**
         * Syndicate this content to third-party sites, if such plugins are installed. It fires the
         * `post/<type>` and `syndicate` events, which the syndication plugins listen to, and does nothing
         * while an import is running or when the entity has no Activity Streams type. A failure is logged
         * and shown to the signed-in member as an error message.
         */
        function syndicate()
        {
            // An import brings in history, not news: nothing is syndicated for it
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return;
            }
            if ($this->getActivityStreamsObjectType()) {
                $event = new \Idno\Core\Event(array('object' => $this, 'object_type' => $this->getActivityStreamsObjectType()));
                try {
                    \Idno\Core\Idno::site()->events()->dispatch('post/' . $this->getActivityStreamsObjectType(), $event);
                    \Idno\Core\Idno::site()->events()->dispatch('syndicate', $event);
                } catch (\Exception $e) {
                    \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_("There was a problem syndicating."));
                    \Idno\Core\Idno::site()->logging()->error($e->getMessage());
                }
            }
        }

        /**
         * Remove this content from third-party sites, if it was syndicated in the first place. It fires
         * the `delete/<type>` and `unsyndicate` events for the plugins that hold the copies.
         */
        function unsyndicate()
        {
            if ($this->getActivityStreamsObjectType()) {
                $event = new \Idno\Core\Event(array('object' => $this, 'object_type' => $this->getActivityStreamsObjectType()));
                \Idno\Core\Idno::site()->events()->dispatch('delete/' . $this->getActivityStreamsObjectType(), $event);
                \Idno\Core\Idno::site()->events()->dispatch('unsyndicate', $event);
            }
        }

        /**
         * Retrieve the record id of the owner of this object (if one exists)
         *
         * @return string|false False when the entity has no owner
         */

        function getOwnerID()
        {
            if (!empty($this->owner)) {
                return $this->owner;
            }

            return false;
        }

        /**
         * Gets the URL slug for this entity, if it exists
         * @return string|false False when no slug is set
         */
        function getSlug()
        {
            if (!empty($this->slug)) {
                return $this->slug;
            }

            return false;
        }

        /**
         * Sets the URL slug of this entity to the given non-empty string, modifying it
         * in the case where the slug is already taken, and returning the modified version
         * of the slug
         * @param string $slug The slug wanted, before it is prepared
         * @param int $max_pieces The maximum number of words in the slug (default: 10)
         * @return bool|string True when the slug was free as given; otherwise the modified slug, with a number added
         */
        function setSlugResilient($slug, $max_pieces = 10)
        {
            // UUID max length is 255 chars; slug length <= 255 - (base URL + year + slash)
            $max_chars = 245 - strlen(\Idno\Core\Idno::site()->config()->getDisplayURL());
            if ($this->setSlug($slug, $max_pieces, $max_chars - 10)) {
                return true;
            }
            // If we've got here, the slug exists, so we need to create a new version
            $slug_extension = 1;
            while (!($modified_slug = $this->setSlug($slug, $max_pieces * 2, $max_chars, $slug_extension))) {
                $slug_extension++;
            }

            return $modified_slug;
        }

        /**
         * Processes the text involved in a slug
         * @param string $slug The text to make a slug from
         * @param int $max_pieces The maximum number of words in the slug (default: 10)
         * @param int $max_chars The maximum number of characters in the slug (default: 255)
         * @param string $slug_extension a value to append on the end of the slug, in case of a prior duplicate
         * @return string The slug: lower case, percent-encoded, no longer than $max_chars before $slug_extension is added,
         *                and `untitled` when nothing is left
         */
        function prepareSlug($slug, $max_pieces = 10, $max_chars = 255, $slug_extension = '')
        {
            $slug = trim($slug);
            if (is_callable('mb_strtolower')) {
                $slug = mb_strtolower($slug, 'UTF-8');
            } else {
                $slug = strtolower($slug);
            }
            $slug = strip_tags($slug);
            $slug = preg_replace('|https?://[a-z\.0-9]+|', '', $slug);
            $slug = preg_replace("/([^A-Za-z0-9%\p{L}\-\_ ])/u", '', $slug);
            $slug = preg_replace("/[ ]+/u", ' ', $slug);
            $slug = implode('-', array_slice(explode(' ', $slug), 0, $max_pieces));

            // trim the source string until the encoded string is <= max_chars
            for ($chars = $max_chars; $chars >= 0; $chars--) {
                $truncated = mb_substr($slug, 0, $chars, 'UTF-8');
                $encoded = rawurlencode(mb_substr($slug, 0, $chars, 'UTF-8'));
                if (strlen($encoded) <= $max_chars) {
                    $slug = $encoded;
                    break;
                }
            }
            if (!empty($slug_extension))
                $slug .= '-' . $slug_extension;

            while (substr($slug, -1) == '-') {
                $slug = substr($slug, 0, strlen($slug) - 1);
            }
            if (empty($slug)) {
                $slug = 'untitled';
            }
            if (is_callable('mb_convert_encoding')) {
                $slug = mb_convert_encoding($slug, 'UTF-8', 'UTF-8');
            }

            return $slug;
        }

        /**
         * Sets the URL slug of this entity to the given non-empty string, returning
         * the sanitized slug on success. A plugin can choose the slug by answering the `entity/slug` event.
         * @param string $slug The slug wanted, before it is prepared
         * @param int $max_pieces The maximum number of words in the slug (default: 10)
         * @param int $max_chars The maximum number of characters in the slug (default: 255)
         * @param string $slug_extension a value to append on the end of the slug, in case of a prior duplicate
         * @return string|false The slug that was set, or false when another entity already has it
         */
        function setSlug($slug, $max_pieces = 10, $max_chars = 255, $slug_extension = '')
        {
            $plugin_slug = \Idno\Core\Idno::site()->events()->triggerEvent('entity/slug', array('object' => $this));
            if (!empty($plugin_slug) && $plugin_slug !== true) {
                return $plugin_slug;
            }
            $slug = $this->prepareSlug($slug, $max_pieces, $max_chars, $slug_extension);

            if (empty($slug)) {
                return false;
            }

            $ia = \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
            $entity = \Idno\Common\Entity::getBySlug($slug);
            $ia = \Idno\Core\Idno::site()->db()->setIgnoreAccess($ia);

            if (!empty($entity)) {
                if ($entity->getID() != $this->getID()) {
                    return false;
                }
            }
            $this->slug = $slug;

            return $slug;

        }

        /**
         * Retrieve a single record by its URL slug.
         *
         * Slugs are stored percent-encoded (see prepareSlug()), but the slug taken from a request
         * may be percent-encoded, with hex digits in either case, or already decoded, depending
         * on the web server. It is looked up as given and then, if nothing was found, in the
         * form prepareSlug() stores.
         *
         * @param string $slug The slug, as stored or as it came in a request
         * @return bool|Entity False for an empty slug, text that is not UTF-8, or no match
         */
        static function getBySlug($slug)
        {
            if (empty($slug) || !is_string($slug)) {
                return false;
            }

            // No slug is anything but UTF-8, and a database may refuse to compare other bytes
            if (!mb_check_encoding($slug, 'UTF-8')) {
                return false;
            }

            if ($entity = static::getOneFromAll(array('slug' => $slug))) {
                return $entity;
            }

            $decoded = rawurldecode($slug);
            if (!mb_check_encoding($decoded, 'UTF-8')) {
                return false;
            }
            $stored = rawurlencode($decoded);
            if ($stored === $slug) {
                return false;
            }

            return static::getOneFromAll(array('slug' => $stored));
        }

        /**
         * Retrieve the Activity Streams object type identifier for this entity. Syndication plugins listen
         * for events named after it (`post/<type>`, `delete/<type>`), and an entity that returns an empty
         * value is never syndicated. This base class answers "entity"; a content type returns its own
         * name, such as "note" or "article".
         *
         * @return string The object type name, such as "entity", "note" or "article"; an empty string keeps the entity from being syndicated
         */

        function getActivityStreamsObjectType()
        {
            return 'entity';
        }

        /**
         * Attaches a stored file to this entity by adding its id, type, size and name to the entity's
         * attachment list. Nothing is saved: call save() afterwards, which also links the file back to the
         * entity so the file endpoint can apply the entity's access setting.
         *
         * @param  \Idno\Entities\File $file_wrapper The stored file
         * @param  bool $embeddable Will the file be embedded in a page? If so, an `.html` or `.js` name gets `.data` added
         *                          and angle brackets are removed from the name, so it cannot run as a script
         */
        function attachFile($file_wrapper, $embeddable = false)
        {
            $file = $file_wrapper->file;
            if (empty($this->attachments) || !is_array($this->attachments)) {
                $this->attachments = array();
            }

            // If a file is embeddable we should not allow XSS-able filenames.
            if ($embeddable) {
                if (substr(strtolower($file['filename']), -5) == '.html' || substr(strtolower($file['filename']), -3) == '.js') $file['filename'] .= '.data';
                $file['filename'] = str_replace('<', '', $file['filename']);
                $file['filename'] = str_replace('>', '', $file['filename']);
            }

            $attachments = $this->attachments;
            // (the file's address is made from its id when the attachment is read, so it follows the site when the site moves: getAttachments())
            $attachments[] = [
                '_id' => $file['_id'],
                'mime-type' => $file['mime_type'],
                'length' => $file['length'],
                'filename' => $file['filename'],
            ];
            $this->attachments = $attachments;
        }

        /**
         * Get the IDs of every stored file that belongs to this entity.
         * Subclasses that keep extra files (eg thumbnails) should extend this.
         *
         * @return string[] The record ids of the stored files
         */
        public function getAttachedFileIDs()
        {
            $ids = [];
            if (!empty($this->attachments) && is_array($this->attachments)) {
                foreach ($this->attachments as $attachment) {
                    if (!empty($attachment['_id'])) {
                        $ids[] = (string) $attachment['_id'];
                    }
                }
            }

            return array_values(array_unique($ids));
        }

        /**
         * Record this entity on each of its stored files (its public id as `attached_entity`, which files made before records were named by id hold alone,
         * and its record id as `attached_entity_id`), so that the file endpoint can enforce this entity's access permissions.
         * Called from save(), once the entity has an id.
         *
         * @return bool false when a file that is there could not be linked (the store failed); a file that is gone is nothing to link
         */
        public function linkAttachedFiles()
        {
            $uuid = $this->publicId();
            $id   = $this->getID();
            if ($uuid === '' || !is_string($id) || $id === '') {
                return true;
            }
            $ids = $this->getAttachedFileIDs();
            if (empty($ids)) {
                return true;
            }
            $fs = \Idno\Core\Idno::site()->filesystem();
            if (empty($fs)) {
                return true;
            }
            // A filesystem that keeps the default updateMetadata() has nothing to link (entity-based file access is not applied there): that is no failure
            if ((new \ReflectionMethod($fs, 'updateMetadata'))->getDeclaringClass()->getName() === \Idno\Files\FileSystem::class) {
                return true;
            }
            $linked = true;
            foreach ($ids as $fileId) {
                try {
                    if ($fs->updateMetadata($fileId, ['attached_entity' => $uuid, 'attached_entity_id' => $id])) {
                        continue;
                    }
                    // (false is a file that is gone, or a store that failed: only the second is a link that did not happen)
                    $gone = method_exists($fs, 'findOneOrThrow') ? !$fs->findOneOrThrow($fileId) : !$fs->findOne($fileId);
                    if (!$gone) {
                        $linked = false;
                    }
                } catch (\Throwable $e) {
                    $linked = false;
                    \Idno\Core\Idno::site()->logging()->warning('Could not link file ' . $fileId . ' to its entity: ' . $e->getMessage());
                }
            }

            return $linked;
        }

        /**
         * Logs and tells the member that a post was not saved because its files could not be tied to it.
         */
        private function refuseForItsFiles(): void
        {
            \Idno\Core\Idno::site()->logging()->error('A post was not saved: its files could not be linked to it (' . $this->getID() . ').');
            \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('This site could not tie your files to the post, so nothing was saved. Please try again.'));
        }

        /**
         * Whether the file endpoint shows this entity's files to anyone: it is public and published.
         *
         * @return bool True when the entity is public and published
         */
        private function showsItsFilesToEveryone(): bool
        {
            $status = $this->getPublishStatus();

            return $this->access === 'PUBLIC' && (empty($status) || $status === 'published');
        }

        /**
         * Delete the stored files in this entity's attachment list and empty the list. The entity is not
         * saved. Unlike deleteStoredFiles(), it leaves the other files the entity keeps (thumbnails).
         */
        function deleteAttachments()
        {
            if ($attachments = $this->getAttachments()) {
                foreach ($attachments as $attachment) {
                    if ($file = \Idno\Entities\File::getByID($attachment['_id'])) {
                        $file->delete();
                    }
                }

                $this->attachments = [];
            }
        }

        /**
         * Delete every stored file of this entity: its attachments and the other files it keeps (getAttachedFileIDs(): a photo's thumbnails). What delete()
         * does once the record is gone. A file that is not there is not an error.
         */
        function deleteStoredFiles()
        {
            $ids = $this->getAttachedFileIDs();
            foreach ($ids as $id) {
                try {
                    if ($file = \Idno\Entities\File::getByID((string) $id)) {
                        $file->delete();
                    }
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->warning('Could not delete a file of a deleted entity: ' . get_class($e));
                }
            }
            $this->attachments = [];
        }

        /**
         * Delete a single attachment by its id: its stored file is deleted and it leaves the attachment list.
         * The entity is not saved. An id that matches no attachment changes nothing.
         * @param string $id The stored file's id
         */
        function deleteAttachment($id)
        {
            // (the stored list, as it is: what getAttachments() makes of it is for readers, and is not written back)
            if (!empty($this->attachments) && is_array($this->attachments) && ($attachments = $this->attachments)) {
                foreach ($attachments as $key => $attachment) {
                    if (is_array($attachment) && isset($attachment['_id']) && (string) $id === (string) $attachment['_id']) {
                        if ($file = \Idno\Entities\File::getByID($attachment['_id'])) {
                            $file->delete();
                        }

                        unset($attachments[$key]);
                    }

                }

                $this->attachments = $attachments;
            }
        }

        /**
         * Returns an array of attachments to this entity. Each is an array with `_id`, `url`, `filename`,
         * `mime-type` and `length` (an attachment kept from 1.x may name its type `mime_type`). Each stored
         * file's `url` is built from the site's current address, so it is right after the site moves.
         * @param bool $cdn Whether a file's address is moved to the site's `attachment_base_host`, when it has one (what a page shows). Pass false for the
         *                  address on the site itself (what other servers and an archive are given).
         * @return array The attachments, in the order stored; empty when there are none
         */
        function getAttachments($cdn = true)
        {
            if (empty($this->attachments) || !is_array($this->attachments)) {
                return array();
            }
            $attachments = $this->attachments;
            $baseHost = \Idno\Core\Idno::site()->config()->attachment_base_host;
            foreach ($attachments as $key => $value) {
                if (!is_array($value)) {
                    continue;
                }
                // a stored file's address is made from its id under the address the site has now; an attachment with no id (a file elsewhere) is as stored
                if (isset($value['_id']) && is_scalar($value['_id']) && (string) $value['_id'] !== '') {
                    $value['url'] = self::storedFileAddress((string) $value['_id'], $value['url'] ?? null, urlencode((string) ($value['filename'] ?? '')));
                    $attachments[$key] = $value;
                }
                if ($cdn && !empty($baseHost) && !empty($value['url'])) {
                    $host = parse_url($value['url'], PHP_URL_HOST);
                    $value['url'] = str_replace($host, $baseHost, $value['url']);
                    if (empty($value['filename'])) {
                        $value['filename'] = basename($value['url']);
                    }
                    if (empty($value['mime_type'])) {
                        $value['mime_type'] = 'application/octet-stream';
                    }
                    $attachments[$key] = $value;
                }
            }

            return $attachments;
        }

        /**
         * The address of a file the site stores, made from the file's id under the address the site has now (`file/<id>/<name>`), so that a site that moves
         * does not keep linking its files to the address it had. A record that stored an address with the file (an attachment of 1.x, or one made before the
         * address was left out) keeps the name that address ends in; an address that is not an http or https address (an archive's relative path) is as stored.
         *
         * @param string      $id           The stored file's id
         * @param mixed       $stored       The address stored with the file, if any
         * @param string|null $fallbackName The name to end the address in when none is stored (already encoded for an address)
         * @return string The address of the file
         */
        static function storedFileAddress(string $id, mixed $stored, ?string $fallbackName = null): string
        {
            $stored = is_string($stored) ? $stored : '';
            $name = (string) $fallbackName;
            if ($stored !== '') {
                if (preg_match('#^https?://#i', $stored) !== 1) {
                    return $stored;
                }
                if (preg_match('#/file/' . preg_quote($id, '#') . '/([^?\#]+)$#', $stored, $matches) !== 1) {
                    // an address that is not the file's own route (a file kept on another site) is as it was stored
                    return $stored;
                }
                $name = $matches[1];
            }

            return \Idno\Core\Idno::site()->config()->url . 'file/' . $id . '/' . $name;
        }

        /**
         * Returns an array of activitypub formatted attachments for this entity: the images in its body.
         * A content type that attaches files (a photo, an audio post) says so in asActivityPubObject().
         * @return array The ActivityPub attachment objects
         */
        function getFormattedAttachments()
        {
            return $this->getFormattedImagesFromBody();
        }

        /**
         * This post as an ActivityPub object. $object is what the site sends for any post
         * (id, type, url, attributedTo, published, to, cc, content, and where they apply name,
         * updated, tag, attachment, inReplyTo, location). A content type overrides this to return
         * it changed, or null when the type is not something to announce to other servers.
         *
         * @param  array $object What the site sends for any post
         * @return array|null The object to send, or null when the post is not announced
         */
        function asActivityPubObject(array $object): ?array
        {
            return $object;
        }

        /**
         * The posts this one answers, for whoever is reading, each with its author and what it said (`Idno\Core\ReplyContext`): a post of this
         * site is read now, a page of another site is what the queue worker fetched and stored. Empty when the post answers nothing, and until
         * the worker has run.
         *
         * @return list<array> One entry for each post this one answers, with its author and what it said; empty when it answers nothing
         */
        function replyContext(): array
        {
            return \Idno\Core\ReplyContext::of($this);
        }

        /**
         * What this post is to the pages it links to, as Microformats properties of its entry: `in-reply-to`, `like-of`, `repost-of`, `bookmark-of`
         * (each a list of addresses) and `rsvp` (a list with the answer). A post of this site that responds to another post of this site is recorded
         * on it from these (`Webmention::recordLocalResponses()`), so they say the same as the post's own page does. A content type overrides this
         * to say what it is; a post that says nothing here is a plain mention of whatever it links to.
         *
         * @return array<string, list<string>> The Microformats property names mapped to the addresses or answers they hold
         */
        function responseProperties(): array
        {
            $targets = array_values(array_filter((array) $this->inreplyto, static fn ($address) => is_string($address) && $address !== ''));

            return $targets === [] ? [] : ['in-reply-to' => $targets];
        }

        /**
         * This post as what is written to the member's AT Protocol account. $source is what the site
         * writes for any post: 'kind' => 'document' with 'title', 'fallback_title', 'html', 'url',
         * 'created', 'created_at', 'tags' and 'langs'. A content type overrides this to return it changed
         * (another kind and that kind's values), or null when the type is not written there at all. The
         * kind 'record' writes a record of any lexicon the type names: 'collection' (its NSID) and
         * 'record' (its fields), with 'refs' and 'blobs' for fields that point at another post's record
         * or hold a picture (docs/developers/plugins/atproto.md).
         *
         * @param  array $source What the site writes for any post
         * @return array|null The values to write, or null when the post is not written to the account
         */
        function asAtProtoSource(array $source): ?array
        {
            return $source;
        }

        /**
         * Delete this entity: its record, its syndicated copies and its stored files.
         *
         * The `delete` event runs first and a listener can stop the deletion by returning a false value.
         * After the record is removed, deleteData() runs, then the `deleted` event fires, and the files are
         * deleted. An entity the moderators took down can only be deleted by an administrator who is not its
         * author. This method does not check canEdit(): the caller does.
         *
         * @return bool|mixed False when the deletion was refused or failed; otherwise what the store returned (true)
         */
        function delete()
        {
            // What the moderators have taken down is evidence: only an administrator who is not its author (or code that has set the database to ignore
            // access: the removal of an account) deletes it, whichever page or protocol the request came through, so no route that deletes without asking
            // canEdit() can be used by its author
            if ($this->isModerated()) {
                $session = \Idno\Core\Idno::site()->session();
                $administrator = $session && $session->isAdmin() && (string) $this->getOwnerID() !== (string) $session->currentUserId();
                if (!$administrator && !\Idno\Core\Idno::site()->db()->getIgnoreAccess()) {
                    return false;
                }
            }

            $event = new \Idno\Core\Event(array('object' => $this));
            $event->setResponse(true);
            if (\Idno\Core\Idno::site()->events()->triggerEvent('delete', array('object' => $this))) {
                $this->unsyndicate();

                if ($return = \Idno\Core\db()->deleteRecord($this->getID(), $this->collection)) {
                    $this->deleteData();
                    \Idno\Core\Idno::site()->events()->triggerEvent('deleted', array('object' => $this));

                    $this->deleteStoredFiles();
                    return $return;
                }
            }

            return false;
        }

        /**
         * Returns the record id of this object, which is what other records store to refer to it.
         * @return string|null Null for an entity that has not been saved
         */
        function getID()
        {
            return $this->_id;
        }

        /**
         * Retrieves an icon for this entity: its owner's picture, or else the current page's icon, or else
         * the site's default logo.
         * @return mixed|string The address of the icon
         */
        function getIcon()
        {
            if ($user = $this->getOwner()) {
                return $user->getIcon();
            }
            if ($page = \Idno\Core\Idno::site()->currentPage()) {
                return $page->getIcon();
            }

            return \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/logos/logo_k.png';
        }

        /**
         * Is called after an entity's record is deleted but before the delete process finishes. Override it
         * to remove anything the content type keeps outside its record.
         *
         * @return bool True when the cleanup succeeded; the base version has nothing to remove and always returns true
         */
        function deleteData()
        {
            return true;
        }

        /**
         * Reads what a request sent and sets it on the entity. A content type overrides this to take its
         * own form fields; this base version takes nothing. The base version does not save: the caller does.
         *
         * @return bool Whether the input was accepted
         */
        function saveDataFromInput()
        {
            // Extend this
            return true;
        }

        /**
         * Set the access group of this object: `PUBLIC`, `SITE` (any signed-in member), or the record id of
         * an access group or a member (private to that member). An empty value means `PUBLIC`, and a member
         * is always public. The public id of a member or a group is converted to the record id.
         *
         * This is for code. A value that came from a request goes through setAccessFromRequest().
         * @param mixed $access The ID of the access group or an AccessGroup object
         * @return bool Always true
         */

        function setAccess($access = -1)
        {
            if (empty($access)) {
                $access = 'PUBLIC';
            }
            if ($access == 'PUBLIC') {
                $this->access = 'PUBLIC';
            }
            if ($access == 'SITE') {
                $this->access = 'SITE';
            }
            if ($this instanceof User) {
                $access = 'PUBLIC';
            }
            // A public id of a member or a group, given by code, is stored as the record id; nothing a request sent reaches here as one (see setAccessFromRequest())
            $this->access = self::recordIdOfPublicId($access, [\Idno\Entities\User::class, \Idno\Entities\AccessGroup::class]) ?? $access;

            return true;
        }

        /**
         * Sets the access of this object from what a request sent, which is one of the signed-in member's own choices: `PUBLIC`, `SITE`, the member's own
         * record id (private to them), the record id of an access group the member may publish to (its owner, or a member of its `write` or `admin` list), or
         * the access this object already has (an edit sends it back; the editor may be someone allowed to edit another member's post). When nothing is sent
         * (the field is missing or empty), an existing object keeps the access it has and a new one is public, as it always was. Anything else (another member's
         * group, an address, any other record's id, a value that is not text, a made-up value) is private: to the owner of an existing object, to the member
         * posting a new one. A value is never turned into a record from an address.
         *
         * Code that is not answering a request (a plugin, an import, the upgrade) calls setAccess().
         *
         * @param mixed $requested The access value the request sent, if any
         * @return bool Always true
         */
        function setAccessFromRequest($requested)
        {
            return $this->setAccess($this->accessFromRequest($requested));
        }

        /**
         * The access value setAccessFromRequest() stores for what a request sent.
         *
         * @param mixed $requested The access value the request sent, if any
         * @return string The access to store: `PUBLIC`, `SITE`, or a record id
         */
        protected function accessFromRequest($requested)
        {
            $current = $this->attributes['access'] ?? null;
            if ($requested === null || $requested === '') {
                // Nothing sent: an edit keeps what the post has, a new post is as public as it always was.
                if (!empty($this->_id)) {
                    return is_string($current) && $current !== '' ? $current : $this->onlyMe();
                }

                return 'PUBLIC';
            }
            if (!is_string($requested) || $requested === '' || strlen($requested) > 255) {
                return $this->onlyMe();
            }
            if ($requested === 'PUBLIC' || $requested === 'SITE') {
                return $requested;
            }
            if (!empty($this->_id) && is_string($current) && $current !== '' && $requested === $current) {
                return $requested;
            }
            $me = \Idno\Core\Idno::site()->session()->currentUser();
            if (!($me instanceof \Idno\Entities\User) || !is_string($me->getID()) || $me->getID() === '') {
                return $this->onlyMe();
            }
            if ($requested === $me->getID()) {
                return $requested;
            }
            $group = \Idno\Entities\AccessGroup::getByID($requested);
            if ($group instanceof \Idno\Entities\AccessGroup && is_string($group->getID()) && $group->getID() !== '' && ($group->canPublish($me->getID()) || $group->isMember($me->getID(), 'admin'))) {
                return $group->getID();
            }

            return $this->onlyMe();
        }

        /**
         * The access that shows this object to its owner alone: the signed-in member's record id, else the owner's it already has.
         *
         * @return string The record id of the owner or signed-in member, or `PRIVATE` when there is nobody to keep it for
         */
        private function onlyMe()
        {
            // A post that has an owner stays the owner's, whoever edits it; a new post is private to the member posting it.
            if (!empty($this->_id) || !empty($this->attributes['owner'])) {
                $owner = $this->getOwnerID();
                if (is_string($owner) && $owner !== '') {
                    return $owner;
                }
            }
            $me = \Idno\Core\Idno::site()->session()->currentUser();
            if ($me instanceof \Idno\Entities\User && is_string($me->getID()) && $me->getID() !== '') {
                return $me->getID();
            }

            // Nobody to keep it for: a value no reader's list holds, never PUBLIC.
            return 'PRIVATE';
        }

        /**
         * Retrieves a version of this entity's title suitable for using in URLs: lower case, letters, digits and
         * hyphens, from the public title
         *
         * @return string The URL-safe title
         */
        function getPrettyURLTitle()
        {
            $clean = preg_replace("/[^a-zA-Z0-9\/_| -]/u", '', $this->getPublicTitle());
            $clean = strtolower(trim($clean, '_'));
            $clean = preg_replace("/[\/_| -]+/u", '-', $clean);

            return urlencode($clean);
        }

        /**
         * Get the name of this entity type: the class name without its namespace, such as `Entry`
         *
         * @return string The class name without its namespace
         */
        function getEntityTypeName()
        {
            return substr(get_class($this), strrpos(get_class($this), '\\') + 1);
        }

        /**
         * Return an array of hashtags (if any) present in this entity's description and in its `tags` attribute.
         * @return array Each tag with its leading `#`, such as `#indieweb`; empty when there is no description
         */
        function getTags()
        {
            if ($descr = $this->getDescription()) {
                if (!empty($this->tags)) {
                    // The stored value may hold things that are no text
                    $descr .= ' ' . implode(' ', \Idno\Core\Tags::texts($this->tags));
                }
                $pattern = '/(?<=^|>|\s)(\#[A-Za-z0-9\_]+)/iu';
                if (preg_match_all($pattern, $descr, $matches)) {
                    if (!empty($matches[0])) {
                        return $matches[0];
                    }
                }
            }

            return array();
        }

        /**
         * Return the entity's hashtags as ActivityPub `Hashtag` objects, each with `type`, `href` (the
         * site's tag page) and `name`.
         * @return array The hashtag objects, empty when there are no hashtags
         */
        function getHashTagObjects()
        {
            $hash_tags = $this->getTags();
            $hash_tags_array = [];
            if (!empty($hash_tags)) {
                if (is_array($hash_tags)) {
                    foreach ($hash_tags as $hash_tag) {
                        $hash_tag_obj = (object) [
                            'type' => 'Hashtag',
                            'href' => \Idno\Core\Idno::site()->config()->url . 'tag/' . ltrim($hash_tag, '#'),
                            'name' => $hash_tag
                        ];
                        $hash_tags_array[] = $hash_tag_obj;
                    }
                    return $hash_tags_array;
                }
            }

            return array();
        }

        /**
         * Retrieve a text description of this entity. A description stored as a list is joined with spaces.
         * @return string Empty when there is none
         */

        function getDescription()
        {
            if (!empty($this->description)) {
                if (is_array($this->description)) {
                    $this->description = implode(' ', $this->description);
                }

                return $this->description;
            }

            return '';
        }

        /**
         * Set the description.
         * @param string $description The new description
         */
        function setDescription($description)
        {
            $this->description = $description;
        }

        /**
         * Retrieves this object's author name: the owner's title
         * @return bool|string False when the entity has no owner
         */
        function getAuthorName()
        {
            if ($owner = $this->getOwner()) {
                return $owner->getTitle();
            }

            return false;
        }

        /**
         * Retrieves this object's author URL: the owner's profile address
         * @return bool|string False when the entity has no owner
         */
        function getAuthorURL()
        {
            if ($owner = $this->getOwner()) {
                return $owner->getURL();
            }

            return false;
        }

        /**
         * Retrieves this object's actorID URI: the ActivityPub actor address of its owner
         * @return bool|string False when the entity has no owner
         */
        function getActivityPubActorID()
        {
            if ($owner = $this->getOwner()) {
                return $owner->getActivityPubActorID();
            }

            return false;
        }

        /**
         * Retrieves the body of this entity as HTML
         * @return string Empty when there is none
         */
        function getBody()
        {
            if (!empty($this->body)) {
                return $this->body;
            }

            return '';
        }

        /**
         * Set the body (HTML)
         * @param string $body The body, as HTML
         */
        function setBody($body)
        {
            $this->body = $body;
            $this->getBody();
        }


        /**
         * Get the URIs of all images in this entity's body HTML
         * @param int $total Stop after this many (default: 0, all)
         * @return array The `src` of each image, in the order they appear
         */
        function getImageSourcesFromBody($total = 0)
        {
            $src = array();
            if ($body = $this->getBody()) {
                // What a person wrote is not always HTML a parser is happy with: its complaints are not this post's failure
                $doc = new \DOMDocument();
                $before = libxml_use_internal_errors(true);
                $doc->loadHTML($body);
                libxml_clear_errors();
                libxml_use_internal_errors($before);
                if ($images = $doc->getElementsByTagName('img')) {
                    foreach ($images as $image) {
                        if ($source = $image->getAttribute('src')) {
                            $src[] = $source;
                            if ($total > 0 && count($src) >= $total) {
                                return $src;
                            }
                        }
                    }
                }
            }

            return $src;
        }

        /**
         * Gets the URI of the first image in this entity's body HTML
         * @return string|false False when the body has no image
         */
        function getFirstImageSourceFromBody()
        {
            if ($src = $this->getImageSourcesFromBody()) {
                return $src[0];
            }

            return false;
        }

        /**
         * Get the ActivityPub Formatted images of all images in this entity's body HTML
         * @return array An object for each image, with `type`, `name` (the alt text), `url` and `mediaType`
         */
        function getFormattedImagesFromBody()
        {
            $images_arr = array();
            if ($body = $this->getBody()) {
                // What a person wrote is not always HTML a parser is happy with: its complaints are not this post's failure
                $doc = new \DOMDocument();
                $before = libxml_use_internal_errors(true);
                $doc->loadHTML($body);
                libxml_clear_errors();
                libxml_use_internal_errors($before);
                if ($images = $doc->getElementsByTagName('img')) {
                    foreach ($images as $image) {
                        if ($source = $image->getAttribute('src')) {
                            $media_mime = self::getMediaMimeType($image->getAttribute('src'));
                            $media_type = explode('/', $media_mime)[0];
                            $formattedImage = (object)[
                                'type' => ucfirst($media_type),
                                'name' => $image->getAttribute('alt'),
                                'url' => $image->getAttribute('src'),
                                'mediaType' => $media_mime
                            ];
                            $images_arr[] = $formattedImage;
                        }
                    }
                }
            }

            return $images_arr;
        }

        /**
         * Gets the mime-type for a given local media url
         * @param string $media_url The address of a file this site stores
         * @return string|false False when the address is not a file this site stores
         */
        static function getMediaMimeType($media_url)
        {
            $media_object = \Idno\Entities\File::getByURL($media_url);
            if ($media_object) {
                return $media_object->file['mime_type'];
            }

            return false;
        }

        /**
         * Retrieves paragraphs from the body, optionally limiting the total number to $total
         * @param int $total Stop after this many (default: 0, all)
         * @return array The HTML of each paragraph
         */
        function getParagraphsFromBody($total = 0)
        {
            $src = array();
            if ($body = $this->getBody()) {
                $doc = new \DOMDocument();
                $doc->loadHTML($body);
                if ($paras = $doc->getElementsByTagName('p')) {
                    foreach ($paras as $para) {
                        $src[] = $doc->saveHTML($para);
                        if ($total > 0 && count($src) >= $total) {
                            return $src;
                        }
                    }
                }
            }

            return $src;
        }

        /**
         * Get the time it would take to read this entity's body, in seconds, counting 200 words a minute.
         * @return int 0 when there is no body
         */
        function getReadingTimeInSeconds()
        {
            if ($body = $this->getBody()) {
                $body = strip_tags($body);
                $words = count(preg_split('~[^\p{L}\p{N}\']+~u', $body)); // ht cito from https://www.php.net/manual/en/function.str-word-count.php

                return (int)ceil(($words / 200) * 60);
            }

            return 0;
        }

        /**
         * Get the time it would take to read this entity's body, in whole minutes, rounded up.
         * @return int 0 when there is no body
         */
        function getReadingTimeInMinutes()
        {
            return (int)ceil($this->getReadingTimeInSeconds() / 60);
        }

        /**
         * Records that a copy of this entity exists on another service (POSSE: publish on your own site,
         * syndicate elsewhere). Syndication plugins call this after they post. A service can hold more than
         * one copy. Nothing is saved: call save() afterwards.
         * @param string $service The name of the service
         * @param string $url The URL of the post
         * @param string $identifier A human-readable account identifier
         * @param string $item_id An Idno-readable item identifier
         * @param string $account_id An Idno-readable account identifier
         * @param array $other_properties (optional) additional properties to store with the link
         * @return bool False, and nothing recorded, when the service or the URL is empty
         */
        function setPosseLink($service, $url, $identifier = '', $item_id = '', $account_id = '', $other_properties = array())
        {
            if (!empty($service) && !empty($url)) {
                $posse = $this->posse;
                if (empty($identifier)) {
                    $identifier = $service;
                }
                $posse[$service][] = array_merge($other_properties, array(
                    'url' => $url,
                    'identifier' => $identifier,
                    'item_id' => $item_id,
                    'account_id' => $account_id
                ));
                $this->posse = $posse;

                return true;
            }

            return false;
        }

        /**
         * Retrieves the copies of this entity on third-party services, as recorded by setPosseLink(): a list
         * for each service name, and each item holds `url`, `identifier`, `item_id` and `account_id`.
         * @return array Empty when there are none
         */
        function getPosseLinks()
        {
            if (!empty($this->posse)) {
                return $this->posse;
            }

            return array();
        }

        /**
         * Retrieve a citation that references this entity, such as `(example.com s/4fG7a)`: the site's host
         * and the entity's short code
         *
         * @return string The citation, with the site's host and the entity's short code
         */
        function getCitation()
        {
            $host = parse_url(\Idno\Core\Idno::site()->config()->getURL(), PHP_URL_HOST);
            $shorturl = $this->getShortURL(false);

            return '(' . $host . ' s/' . $shorturl . ')';
        }

        /**
         * Retrieve a short URL that references this entity. An entity with no short code is given one and
         * saved first, so asking for it can write to the store.
         * @param bool $complete True for the whole address (`https://example.com/s/4fG7a`), false for the code alone
         * @param bool $url_schema Whether the whole address starts with the site's scheme (`https://`); false gives
         *                         the host and path only
         * @return null|string The short code, or the short address when $complete is true
         */
        function getShortURL($complete = true, $url_schema = true)
        {
            if (empty($this->shorturl)) {
                $this->setShortURL();
            }
            if ($complete) {
                if ($url_schema) {
                    $host = \Idno\Core\Idno::site()->config()->url;
                } else {
                    $host = \Idno\Core\Idno::site()->config()->host . '/';
                }

                return $host . 's/' . $this->shorturl;
            }

            return $this->shorturl;
        }

        /**
         * A number written with the letters and digits a short address is made of.
         *
         * @param int $id The number to write
         * @param string $alphabet The characters the number is written in, in order of value; its length is the base
         * @return string The number written in that alphabet; an empty string for zero
         */
        private static function shortenNumber($id, $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ')
        {
            $base  = strlen($alphabet);
            $short = '';
            while ($id) {
                $id    = ($id - ($r = $id % $base)) / $base;
                $short = $alphabet[$r] . $short;
            }

            return $short;
        }

        /**
         * Gives this entity a new random short code that no other entity uses, and saves the entity.
         * @return string The code
         */
        function setShortURL()
        {
            $code = self::shortenNumber(random_int(1, mt_getrandmax()));
            while ($entity = static::getByShortURL($code)) {
                $code = self::shortenNumber(random_int(1, mt_getrandmax()));
            }
            $this->shorturl = $code;
            $this->save();

            return $this->shorturl;
        }

        /**
         * Retrieve a single record by its short URL
         * @param string $url The short code, or the whole short address of this site (`https://example.com/s/4fG7a`)
         * @return bool|Entity False when it is not a short code or address of this site, or no record has it
         */
        static function getByShortURL($url)
        {
            if (!is_string($url)) {
                return false;
            }
            // The short link's address, on any of the site's addresses, is the code under /s/; any other address is no code
            if (preg_match('#^https?://#i', $url) === 1) {
                $path = \Idno\Core\Idno::container()->get(\Idno\Legacy\LegacyIdentityAddresses::class)->current()->pathOn($url);
                $url = $path !== null && preg_match('#^/s/([^/]+)/?$#', $path, $matches) === 1 ? $matches[1] : '';
            }
            if (empty($url)) {
                return false;
            }

            return static::getOneFromAll(array('shorturl' => $url));
        }

        /**
         * Retrieve a short description of this page suitable for including in page metatags: the stored
         * `short_description` when there is one, otherwise the first words of the description with the markup removed.
         *
         * @param int $words Number of words to limit to, if we're generating a short description on the fly (default: 25)
         * @return string The short description
         */

        function getShortDescription($words = 25)
        {
            if (!empty($this->short_description)) {
                return $this->short_description;
            }

            $description = strip_tags($this->getDescription());
            $description = implode(' ', array_slice(explode(' ', $description), 0, $words));

            return $description;
        }

        /**
         * The body made ready to show or send: web addresses become links, hashtags become links to the tag
         * pages, a note's plain text gets paragraphs, and line breaks are removed.
         * @return string HTML
         */

        function getFormattedContent()
        {
            $body = \Idno\Core\Idno::site()->template()->parseHashtags(\Idno\Core\Idno::site()->template()->parseURLs($this->body, '', false));
            if ( 'note' === $this?->getActivityStreamsObjectType()) {
                // note plaintext needs autop
                $body = \Idno\Core\Idno::site()->template()->autop($body);
            }
            $body = preg_replace('/\R+/', '', $body);
            return $body;
        }

        /**
         * Return a URI endpoint to edit this object, such as `https://example.com/entry/edit/<id>`
         *
         * @return string The edit address
         */
        function getEditURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $this->getClassSelector() . '/edit/' . $this->getID();
        }

        /**
         * Return a URI endpoint to delete this object, such as `https://example.com/entry/delete/<id>`
         *
         * @return string The delete address
         */
        function getDeleteURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $this->getClassSelector() . '/delete/' . $this->getID();
        }

        /**
         * Retrieve the Microformats 2 root-level object type for this entity.
         * By default, this is 'h-entry'. A content type that is not an entry, such as an event, overrides it.
         *
         * @return string The Microformats 2 class name, such as `h-entry`
         */
        function getMicroformats2ObjectType()
        {
            return 'h-entry';
        }

        /**
         * Can a specified user (either an explicitly specified user ID
         * or the currently logged-in user if this is left blank) edit
         * this entity?
         *
         * Nobody can edit while no one is signed in, whoever is asked about. Beyond that, the answer is no for a
         * member who may not write to the site, is banned or has closed the account, and for anyone but an
         * administrator who is not the author when the moderators took the entity down. Administrators and
         * the owner can edit. For a published entity in an access group, a member with write or admin rights
         * in the group can. Last, the `canEdit` event decides, and a plugin may allow it.
         *
         * @param string $user_id A member's record id; empty for the signed-in member. Any other value answers false.
         * @return bool True when the member may edit this entity
         */

        function canEdit($user_id = '')
        {

            if (!\Idno\Core\Idno::site()->session()->isLoggedOn()) return false;

            // No argument: the signed-in member. An id is a non-empty string naming a member; anything else answers no (never the signed-in member in its place)
            if ($user_id === '' || $user_id === null) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
            }
            if (!is_string($user_id) || $user_id === '') return false;
            if (!\Idno\Core\Idno::site()->canWrite($user_id)) return false;

            if ($user_id === \Idno\Core\Idno::site()->session()->currentUserId()) {
                $user = \Idno\Core\Idno::site()->session()->currentUser();
            } else {
                $user = User::getByIdCached($user_id);
            }
            if (!$user instanceof User || $user->isBanned() || $user->isClosed()) return false;

            // What the moderators have taken down can only be changed by an administrator, and not by its author even if they are one (no group, no plugin's
            // canEdit listener is asked)
            if ($this->isModerated() && (!$user->isAdmin() || (string) $this->getOwnerID() === (string) $user_id)) return false;

            if ($user->isAdmin()) {
                return true;
            }

            if ((string) $user_id !== '' && (string) $this->getOwnerID() === (string) $user_id) return true;

            // Check against access groups
            if ($this->getPublishStatus() == 'published') {
                $access = $this->getAccess();
                if ($access instanceof \Idno\Entities\AccessGroup) {

                    // If the user has been added to write
                    if ($access->isMember($user_id, 'write')) {
                        return \Idno\Core\Idno::site()->events()->triggerEvent('canEdit', array('object' => $this, 'user_id' => $user_id, 'access_group' => $access));
                    }

                    // If the user is an ADMIN member of the access group
                    if ($access->isMember($user_id, 'admin')) {
                        return \Idno\Core\Idno::site()->events()->triggerEvent('canEdit', array('object' => $this, 'user_id' => $user_id, 'access_group' => $access));
                    }
                }
            }

            return \Idno\Core\Idno::site()->events()->triggerEvent('canEdit', array('object' => $this, 'user_id' => $user_id), false);

        }

        /**
         * Can a specified user (either an explicitly specified user ID
         * or the currently logged-in user if this is left blank) view
         * this entity?
         *
         * A draft or taken-down entity is for its owner and administrators only, as is a banned member's
         * profile and whatever a closing account owns. Otherwise the access setting decides: public is for
         * everyone, site is for any signed-in member, an access group is for its members, and a member's own
         * id is for that member. Administrators can read everything not hidden above. Last, the `canRead`
         * event decides, and a plugin may allow it.
         *
         * @param string $user_id A member's record id; empty for the signed-in member
         * @return bool True when the member may read this entity
         */

        function canRead($user_id = '')
        {
            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserId();
            }

            // Unpublished entities are for their owner and admins only, whatever their access setting
            if ($this->isHiddenByPublishStatus($user_id)) return false;

            // A member whose ban hides the profile is for administrators alone, at whatever address the member is asked for
            if ($this instanceof User && $this->isHiddenByBan()) {
                $viewer = $user_id ? User::getByIdCached($user_id) : false;
                if (!($viewer instanceof User && $viewer->isAdmin())) return false;
            }

            // What an account that is being deleted owns is for administrators alone (see User::isClosed())
            // (not what the site keeps, a static page an administrator wrote: AccountContent)
            if (!($this instanceof User) && !empty($this->owner) && \Idno\Core\AccountRegistry::isClosed($this->owner) && !\Idno\Core\AccountContent::keeps(['entity_subtype' => static::class])) {
                $viewer = $user_id ? User::getByIdCached($user_id) : false;
                if (!($viewer instanceof User && $viewer->isAdmin())) return false;
            }

            $access = $this->getAccess();

            if ($access == 'PUBLIC') return true;
            if ($access == 'SITE' && \Idno\Core\Idno::site()->session()->isLoggedIn()) return true;
            if ((string) $user_id !== '' && (string) $this->getOwnerID() === (string) $user_id) return true;

            if ($user = User::getByIdCached($user_id)) {
                if ($user->isAdmin()) {
                    return true;
                }
            }

            //if ($this->getPublishStatus() == 'published') {
            if ($access instanceof \Idno\Entities\AccessGroup) {

                // If the user is a regular member of the access group
                if ($access->isMember($user_id)) {
                    return \Idno\Core\Idno::site()->events()->triggerEvent('canRead', array('object' => $this, 'user_id' => $user_id, 'access_group' => $access));
                }

                // If the user is an ADMIN member of the access group
                if ($access->isMember($user_id, 'admin')) {
                    return \Idno\Core\Idno::site()->events()->triggerEvent('canRead', array('object' => $this, 'user_id' => $user_id, 'access_group' => $access));
                }
            }
            //}

            return \Idno\Core\Idno::site()->events()->triggerEvent('canRead', array('object' => $this, 'user_id' => $user_id), false);
        }

        /**
         * Retrieves the access group that this entity belongs to
         * @param boolean $idOnly Should we return the ID only? (Default: false)
         * @return \Idno\Entities\AccessGroup|string|null The text `PUBLIC` or `SITE` as is. Any other value is
         *         loaded as the record it names (an access group, or a member for a private entity), which
         *         is false or null when the record is gone. With $idOnly, the stored value as it is.
         */

        function getAccess($idOnly = false)
        {
            $access = $this->access;
            if (!$idOnly && $access != 'PUBLIC' && $access != 'SITE') {
                $access = \Idno\Core\Idno::site()->db()->getObject($access);
            }

            return $access;
        }

        /**
         * Is this entity public: its access is `PUBLIC`
         *
         * @return bool True when the entity's access is `PUBLIC`
         */
        function isPublic()
        {
            $access = $this->getAccess();
            if ($access == 'PUBLIC') {
                return true;
            }

            return false;
        }

        /**
         * Retrieves the addressees of this entity for ActivityPub's `to` field: the public collection for a
         * public entity, and nobody for any other
         * @return array The addresses the entity is addressed to
         */

        function getAddressedTo()
        {
            $to = [];
            if ($this->isPublic()) {
                $to[] = 'https://www.w3.org/ns/activitystreams#Public';
            }

            return $to;
        }

        /**
         * Is this entity a reply to another entity? It is when it has an `inreplyto` address.
         *
         * @return bool True when the entity has an `inreplyto` address
         */
        function isReply()
        {
            if (!empty($this->inreplyto)) {
                return true;
            }

            return false;
        }

        /**
         * Get the URLs of the objects this entity is in reply to.
         *
         * This only reads: the entity keeps the value in the form it has (some entities,
         * an RSVP for example, hold a single URL as a string and expect to find it so).
         *
         * @return array|bool The addresses as a list, even when one is stored as text; false when this is not a reply
         */
        function getReplyToURLs()
        {
            if (!empty($this->inreplyto)) {
                if (!is_array($this->inreplyto)) {
                    return [$this->inreplyto];
                }

                return $this->inreplyto;
            }

            return false;
        }

        /**
         * Returns the database collection that this object should be
         * saved as part of
         *
         * @return string The name of the collection the entity is stored in
         */
        function getCollection()
        {
            return $this->collection;
        }

        /**
         * Populate the attributes of this object from an array, as the store does when it loads a record.
         * Each key is set over the attribute of the same name; attributes not named are kept. An empty or
         * non-array value does nothing.
         *
         * @param array $array The attributes to set, by name
         */
        function loadFromArray($array)
        {
            if (!empty($array) && is_array($array)) {
                foreach ($array as $key => $value) {
                    $this->attributes[$key] = $value;
                }
            }
        }

        /**
         * Store this object's attributes and class information as
         * an array: the attributes, plus `entity_subtype` holding the class name, which is how the store
         * knows which class to build when it loads the record. A content type overrides this to add
         * or change what is stored.
         *
         * @return array<string, mixed> The attributes plus `entity_subtype`
         */

        function saveToArray()
        {
            $array = $this->attributes;
            $array['entity_subtype'] = get_class($this);

            return $array;
        }

        /**
         * Generate a base metadata array for use in feeds: the lower-case content type name under `type`.
         * A content type adds its own keys.
         *
         * @return array<string, mixed> The metadata, with the content type name under `type`
         */
        function getMetadataForFeed()
        {
            $meta = array();
            $meta['type'] = strtolower($this->getContentTypeTitle());
            return $meta;
        }

        /**
         * Draws this entity using the generic template entity/EntityClass
         * (note that the namespace is stripped) and the current default template.
         * If entity/EntityClass doesn't exist, the template entity/templateType
         * is tried as a fallback (eg entity/default or entity/rss).
         *
         * @param bool $feed_view If set to true, draws a version of the entity suitable for including in a feed, eg
         *                   RSS (false by default)
         * @param string $suffix If set, adds a suffix to the template name. eg entity/Entry becomes entity/Entry/suffix.
         *                   If the template doesn't exist, the template will still fall back to entity/templateType.
         *
         * @return string The rendered entity.
         */
        function draw($feed_view = false, $suffix = '')
        {
            $t = clone \Idno\Core\Idno::site()->template();

            if ($this instanceof User) {
                $params = ['user' => $this, 'feed_view' => $feed_view];
            } else {
                $params = ['object' => $this, 'feed_view' => $feed_view];
            }

            if (!empty($suffix)) $suffix = '/' . $suffix;

            $view_name = 'entity/' . $this->getClassName(true) . $suffix;

            $return = Idno::site()->events()->triggerEvent('entity/draw', ['feed_view' => $feed_view, 'view' => $view_name, 'object' => $this], false);

            if (!$return) {
                $return = $t->__($params)->draw($view_name, false);
                if ($return === false) {
                    $return = $t->__($params)->draw('entity/default');
                }
            }

            return $return;
        }

        /**
         * Draws the form to edit this entity using the generic template entity/EntityClass/edit
         * (note that the namespace is stripped) and the current default template. A listener of
         * `entity/drawEdit` can supply the form instead.
         *
         * @return string|false The rendered form; false when there is no template for it
         */
        function drawEdit()
        {
            $t = \Idno\Core\Idno::site()->template();

            $view_name = 'entity/' . $this->getClassName(true) . '/edit';
            $return = Idno::site()->events()->triggerEvent('entity/drawEdit', ['view' => $view_name, 'object' => $this], false);

            if (!$return) {
                $return = $t->__(array(
                    'object' => $this
                ))->draw('entity/' . $this->getFullClassName(true) . '/edit');
            }

            if ($return === false) {
                $return = $t->__(array(
                    'object' => $this
                ))->draw('entity/' . $this->getClassName() . '/edit');
            }

            return $return;
        }

        /**
         * Serialize this entity for the JSON a page or the API prints: id, public id, plain and formatted
         * content, title, type, published and updated times, address, the location the viewer may be told,
         * tags, syndication links, the owner as `actor`, attachments and annotations. The `uuid`
         * is the public id for other servers, or false before the first save.
         * @return array|mixed The entity as an array, ready to be encoded as JSON
         */
        public function jsonSerialize(): mixed
        {
            $object = array(
                'id' => "" . $this->getID(),
                'uuid' => $this->publicId() ?: false,
                'content' => strip_tags($this->getDescription()),
                'formattedContent'
                => \Idno\Core\Idno::site()->template()->autop($this->getDescription()),
                'displayName' => $this->getTitle(),
                'objectType' => $this->getActivityStreamsObjectType(),
                'published' => date(\DateTime::RFC3339, $this->created),
                'updated' => date(\DateTime::RFC3339, $this->updated),
                'url' => $this->getURL()
            );
            // Where the entity is, as far as whoever asks may be told
            $location = $this->location();
            foreach (['latitude' => 'latitude', 'longitude' => 'longitude', 'placename' => 'placeName', 'address' => 'address'] as $part => $parameter_name) {
                if (!empty($location[$part])) {
                    $object[$parameter_name] = $location[$part];
                }
            }

            $extra_properties = [
                'tags' => 'tags',
                'username' => 'username'
            ];

            foreach ($extra_properties as $property => $parameter_name) {
                if (!empty($this->$property)) {
                    $object[$parameter_name] = $this->$property;
                }
            }

            if (isset($this->posse)) {
                $object['syndication'] = $this->posse;
            }

            if ($owner = $this->getOwner()) {
                if ($owner != $this) {
                    $object['actor'] = $owner;
                }
            }

            if ($attachments = $this->getAttachments()) {
                foreach ($attachments as $attachment) {
                    if (empty($attachment['mime-type'])) {
                        $attachment['mime-type'] = 'application/octet-stream';
                    }
                    if (empty($attachment['length'])) {
                        $attachment['length'] = 0;
                    }
                    $object['attachments'][] = [
                        'filename' => $attachment['filename'],
                        'url' => preg_replace('/^(https?:\/\/\/)/u', \Idno\Core\Idno::site()->config()->url, $attachment['url']),
                        'mime-type' => $attachment['mime-type'],
                        'length' => $attachment['length']
                    ];
                }
            }

            if (!empty($this->annotations)) {
                $object['annotations'] = is_array($this->annotations) ? array_map(fn ($list) => is_array($list) ? $this->withCanonicalAnnotationAddresses($this->withoutHiddenMembersAnnotations($list)) : $list, $this->annotations) : $this->annotations;
            }

            return $object;
        }

        /**
         * Builds this entity as one `item` element of an RSS feed.
         *
         * The item has the title (or the first words of the text, or "New <content type>"), the address, the
         * public id as `guid`, the publication date, the owner as `dc:creator`, the drawn entity as the
         * description, a location, attachments as enclosures, and the tags as categories. A draft or a
         * non-public entity is marked `draft` or `private` in `wp:status`, so an importer does not publish it.
         *
         * @param array $vars `wxr_mode` (true) adds the extra elements a WordPress import reads: post id,
         *                    dates, name, `content:encoded` and the replies as comments. `nocdata` (true)
         *                    puts the description in as markup rather than a CDATA section.
         * @return \DOMElement The item, owned by a new document of its own
         */
        public function rssSerialise(array $vars = [])
        {

            $item = $this;
            $wxr_mode = !empty($vars['wxr_mode']);

            $page = new \DOMDocument();

            $title = $item->getTitle();
            if (empty($title)) {
                if ($description = $item->getShortDescription(5)) {
                    $title = $description;
                } else {
                    $title = 'New ' . $item->getContentTypeTitle();
                }
            }
            $rssItem = $page->createElement('item');
            $rssItem->appendChild($page->createElement('title', htmlspecialchars($title)));
            $rssItem->appendChild($page->createElement('link', $item->getSyndicationURL()));
            $rssItem->appendChild($page->createElement('guid', $item->publicId()));
            $rssItem->appendChild($page->createElement('pubDate', date(DATE_RSS, $item->created)));

            // Needed for WP import into Idno. A draft, and a post that is not public, say so: whoever
            // imports the file must not publish what was never published.
            $publishStatus = $item->getPublishStatus();
            if (!empty($publishStatus) && $publishStatus != 'published') {
                $exportedStatus = 'draft';
            } else if (!empty($item->access) && $item->access != 'PUBLIC') {
                $exportedStatus = 'private';
            } else {
                $exportedStatus = 'publish';
            }
            $rssItem->appendChild($page->createElement('wp:post_type', 'post'));
            $rssItem->appendChild($page->createElement('wp:status', $exportedStatus));

            // WXR-specific item elements
            if ($wxr_mode) {
                $rssItem->appendChild($page->createElement('wp:post_id', (string)$item->getID()));
                $rssItem->appendChild($page->createElement('wp:post_date', date('Y-m-d H:i:s', $item->created)));
                $rssItem->appendChild($page->createElement('wp:post_date_gmt', gmdate('Y-m-d H:i:s', $item->created)));

                $slug = $item->getSlug();
                if (empty($slug)) {
                    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($title)));
                    $slug = trim($slug, '-');
                    if (empty($slug)) {
                        $slug = (string)$item->getID();
                    }
                }
                $rssItem->appendChild($page->createElement('wp:post_name', htmlspecialchars($slug)));
            }

            $owner = $item->getOwner();
            if (!empty($owner)) {
                $rssItem->appendChild($page->createElement('dc:creator', "{$owner->title}"));
            } else {
                $rssItem->appendChild($page->createElement('dc:creator', "Deleted User"));
            }

            // Draw content once and reuse for both description and content:encoded
            $drawn_content = $item->draw(true);

            $description = $page->createElement('description');
            if (empty($vars['nocdata'])) {
                $description->appendChild($page->createCDATASection($drawn_content));
            } else {
                $tpl = new \DOMDocument;
                $tpl->loadHtml($drawn_content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
                $description->appendChild($page->importNode($tpl->documentElement, true));
                unset($tpl);
            }
            $rssItem->appendChild($description);

            // WXR: add content:encoded (WordPress reads this preferentially over description)
            if ($wxr_mode) {
                $contentEncoded = $page->createElement('content:encoded');
                $contentEncoded->appendChild($page->createCDATASection($drawn_content));
                $rssItem->appendChild($contentEncoded);
            }

            unset($drawn_content);

            $location = $item->location();
            if (is_numeric($location['latitude'] ?? null) && is_numeric($location['longitude'] ?? null)) {
                $rssItem->appendChild($page->createElement('geo:lat', (string) $location['latitude']));
                $rssItem->appendChild($page->createElement('geo:long', (string) $location['longitude']));
            }
            if ($attachments = $item->getAttachments()) {
                foreach ($attachments as $attachment) {
                    if (!empty($attachment['url'])) { // Only include attachments with set URLs
                        $enclosureItem = $page->createElement('enclosure');
                        $enclosureItem->setAttribute('url', $attachment['url']);
                        $enclosureItem->setAttribute('type', $attachment['mime-type']);
                        $enclosureItem->setAttribute('length', $attachment['length']);
                        $rssItem->appendChild($enclosureItem);
                    }
                }
            }
            if ($tags = $item->getTags()) {
                foreach ($tags as $tag) {
                    $tagItem = $page->createElement('category', $tag);
                    $rssItem->appendChild($tagItem);
                }
            }

            // WXR: export comments from annotations
            if ($wxr_mode) {
                $allAnnotations = $item->getAllAnnotations();
                if (!empty($allAnnotations)) {
                    $commentId = 1;
                    foreach ($allAnnotations as $subtype => $annotations) {
                        if (!in_array($subtype, ['reply', 'comment'])) {
                            continue;
                        }
                        foreach ($item->withCanonicalAnnotationAddresses($annotations) as $annotation) {
                            $wpComment = $page->createElement('wp:comment');
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_id', (string)$commentId++)
                            );
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_author',
                                htmlspecialchars(!empty($annotation['owner_name']) ? $annotation['owner_name'] : 'Anonymous'))
                            );
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_author_url',
                                htmlspecialchars(!empty($annotation['owner_url']) ? $annotation['owner_url'] : ''))
                            );

                            $commentContent = $page->createElement('wp:comment_content');
                            $commentContent->appendChild(
                                $page->createCDATASection(!empty($annotation['content']) ? $annotation['content'] : '')
                            );
                            $wpComment->appendChild($commentContent);

                            $commentDate = !empty($annotation['time']) ? $annotation['time'] : time();
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_date', date('Y-m-d H:i:s', $commentDate))
                            );
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_date_gmt', gmdate('Y-m-d H:i:s', $commentDate))
                            );
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_approved', '1')
                            );
                            $wpComment->appendChild(
                                $page->createElement('wp:comment_type', 'comment')
                            );

                            $rssItem->appendChild($wpComment);
                        }
                    }
                }
            }

            return $rssItem;
        }

        /**
         * Get the routing regular expression for a post's own address: one layout, `/YYYY/<slug>`. The route
         * holds one matching group, the post's slug. (Before a post's address had one layout a site could choose
         * another; an address in either other layout the site offered is sent to the post's own by
         * `\Idno\Legacy\Placeholder\PermalinkOtherLayout`.)
         * @return string The pattern, with one group that matches the slug
         */
        static function getPermalinkRoute()
        {
            // Any one path segment: the path may arrive percent-encoded or decoded
            // (see getBySlug()). No dot, so that file names are never slugs.
            return '/[0-9]{4}/([^/.]+)';
        }

        /**
         * Return the address where this object is viewed. The first of these is used: an address set on the
         * entity (`url`), its `canonical` address, `/<year>/<slug>` on this site, the public id of a saved
         * entity, and last the edit address, for an entity that is not saved and has no slug.
         *
         * Passing true as the first argument skips the public id and gives the edit address instead of it.
         *
         * @return string The address where the entity is viewed
         */

        function getURL()
        {

            // If we have a URL override, use it
            if (!empty($this->url)) {
                return $this->url;
            }

            if (!empty($this->canonical)) {
                return $this->canonical;
            }

            // a post's address has one layout: /YYYY/<slug>
            if ($this->getSlug()) {
                return \Idno\Core\Idno::site()->config()->getDisplayURL() . date('Y', $this->created) . '/' . $this->getSlug();
            }

            $new = false;
            if ($args = func_get_args()) {
                if ($args[0] === true) {
                    $new = true;
                }
            }

            $id = $this->getID();
            if (!$new && !empty($id)) {
                $uuid = $this->publicId();
                if (!empty($uuid)) {
                    return $uuid;
                }
            }

            return $this->getEditURL();

        }

        /**
         * Returns the URL of this object, or the URL of the contained object if this is a container.
         * A plain entity is not a container, so this is getURL().
         *
         * @return string The address of the entity or of the object it contains
         */
        function getObjectURL()
        {
            return $this->getURL();
        }

        /**
         * The address to link to on a page: getURL(), with a random `rnd` parameter added when the site
         * setting `unique_urls` is on, so a browser or cache does not reuse an old copy.
         *
         * @return string The address to link to on a page
         */
        function getDisplayURL()
        {
            $url = $this->getURL();
            if (\Idno\Core\Idno::site()->config()->unique_urls) {
                //$url = \Idno\Core\Idno::site()->template()->getURLWithVar('rnd', rand(0, 999999), $url);
                $url = \Idno\Core\Idno::site()->template()->getURLWithVar('rnd', mt_rand(), $url);
            }

            return $url;
        }

        /**
         * The address to give a service a post is syndicated to; the same as getDisplayURL(), and the
         * one to override if syndicated copies need a different link back.
         *
         * @return string The address to give to the service the post is syndicated to
         */
        function getSyndicationURL()
        {
            return $this->getDisplayURL();
        }

        /**
         * Many properties in mf2 can have either a simple string value or a complex
         * object value, "u-in-reply-to h-cite" is a common example. This function
         * takes a possibly mixed array, and returns an array of only strings (an object contributes its
         * `url` properties).
         * @param array $arr A list of URL strings or mf2 objects
         * @param bool $filter_urls If true (default), will remove URL parameters and anchors
         * @return array The address strings, in the order found
         */
        static function getStringURLs($arr, $filter_urls = true)
        {
            $result = [];
            foreach ($arr as $value) {
                if (is_string($value)) {
                    if ($filter_urls) {
                        $value = explode('?', $value)[0];
                        $value = explode('#', $value)[0];
                    }
                    $result[] = $value;
                } else if (is_array($value) && !empty($value['properties']) && !empty($value['properties']['url'])) {
                    foreach ($value['properties']['url'] as $url) {
                        if ($filter_urls) {
                            $url = explode('?', $url)[0];
                            $url = explode('#', $url)[0];
                        }
                        $result[] = $url;
                    }
                }
            }
            return $result;
        }

        /**
         * Add webmentions as annotations based on Microformats 2 data.
         *
         * The mentioning page's main h-entry becomes a reply, like, share, RSVP or plain mention, written
         * by the page's author. The page is known by the address it gives itself, unless that is an address
         * of this site, so one page sending again replaces its own annotations rather than adding more, and
         * what it no longer says is removed. A source that answers 410 Gone withdraws what it sent. The
         * annotations are saved, and the `annotation/add/<type>` events fire, only when something changed.
         * A reply to a post of another site is sent a webmention in turn.
         *
         * @param string $source The source URL
         * @param string $target The target URL (i.e., the page on this site that was pinged)
         * @param array $source_response The Webservice response from fetching the source page
         * @param array $source_mf2 Parsed Microformats 2 content from $source
         * @return bool Success; false when the page has nothing usable, or a mention could not be stored
         */
        function addWebmentions($source, $target, $source_response, $source_mf2)
        {
            if ($source_response['response'] == 410) {
                // a source that has gone withdraws its mention; one that was never stored changes nothing, and nothing is saved or announced for it
                if ($this->removeWebmentionAnnotations($source)) {
                    $this->saveAnnotations();
                }

                return true;
            }
            $return = false;
            if (!empty($source_mf2) && !empty($source_mf2['items']) && is_array($source_mf2['items'])) {

                // At this point, we don't know who owns the page or what the content is.
                // First, we'll initialize some variables that we're interested in filling.

                $mentions = array('owner' => array(), 'mentions' => array()); // Content owner and usable webmention items

                // Get the page title from the source content
                $title = Webmention::getTitleFromContent($source_response['content'], $source);

                // primary h-entry on the page
                $primary = Webmention::findRepresentativeHEntry($source_mf2, $source, ['h-entry']);
                $author = Webmention::findAuthorHCard($source_mf2, $source, $primary);

                // Convert the h-entry to one or more mentions
                if ($primary) {
                    $mentions = $this->addWebmentionItem($primary, $author, $mentions, $source, $target, $title);
                }

                if (!empty($mentions['mentions']) && !empty($mentions['owner'])) {
                    $return = true;
                    if (empty($mentions['owner']['photo'])) {
                        $mentions['owner']['photo'] = '';
                    }
                    if (empty($mentions['owner']['url'])) {
                        $mentions['owner']['url'] = $source;
                    }
                    if (empty($mentions['owner']['name'])) {
                        $mentions['owner']['name'] = 'Web user';
                    }
                    if (empty($mentions['title'])) {
                        $mentions['title'] = '';
                    }
                    $before = is_array($this->annotations) ? $this->annotations : [];
                    $hosts = new \Idno\Identity\TargetHosts((string)\Idno\Core\Idno::site()->config()->getURL());
                    // A member of this site cannot be shown as the author of a page of another site
                    // (every address is judged as it will be stored: cleaned once, here, the way addAnnotation() cleans it)
                    $cleanSource = self::cleanAnnotationAddress($source);
                    if ($cleanSource === '') {
                        // no address of the page can be kept: nothing is stored, and nothing changes
                        return $return;
                    }
                    $ownerUrl = self::cleanAnnotationAddress($mentions['owner']['url']);
                    if ($ownerUrl !== '' && $hosts->isOnSiteHost($ownerUrl) && !$hosts->isOnSiteHost($cleanSource)) {
                        $ownerUrl = '';
                    }
                    $mentions['owner']['url'] = $ownerUrl;
                    $kept = [];

                    foreach ($mentions['mentions'] as $mention) {
                        if (!empty($mention['url'])) {
                            $permalink = $mention['url'][0]; //implode('', $mention['url']);
                        } else {
                            $permalink = $source;
                        }

                        // Special exemption for bridgy
                        if ((strpos($source, 'https://brid-gy.appspot.com/') !== false) && in_array($mention['type'], array('like', 'share', 'rsvp'))) {
                            $permalink = \Idno\Core\Idno::site()->template()->getURLWithVar('known_from', $source, implode('', $mention['url']));
                        }
                        // An address that can't be kept is replaced by the page that sent the
                        // webmention, so that the same page sending again replaces its annotation
                        $permalink = self::cleanAnnotationAddress($permalink);
                        if ($permalink === '') {
                            $permalink = $cleanSource;
                        }
                        // The address the source page declares for itself is its identity only when it is another site's: anyone can write one of
                        // this site's, and it would name (and replace) an annotation made here
                        if ($hosts->isOnSiteHost($permalink)) {
                            $permalink = $cleanSource;
                        }
                        // ... and the address another page's annotation is known by is that page's, never this one's
                        if ($permalink !== $cleanSource && $this->isAnnotationAddressOfAnotherSource($permalink, $source)) {
                            $permalink = $cleanSource;
                        }
                        // a source that gives no date is dated by the first time it was stored: sending it again is not a change
                        $created = $mention['created'];
                        if (empty($created)) {
                            $created = $this->storedWebmentionTime($before, $permalink);
                        }
                        $fields = is_array($mention['fields']) ? $mention['fields'] : [];
                        $fields['webmention_source'] = $source;
                        $key = null;
                        if (!$this->addAnnotation($mention['type'], $mentions['owner']['name'], $mentions['owner']['url'], $mentions['owner']['photo'], $mention['content'], $permalink, $created, $mention['title'], $fields, true, false, false, $key)) {
                            $return = false;
                        } elseif ($key !== null) {
                            // the key addAnnotation() actually used
                            $kept[] = $key;
                        }
                    }
                    // What this page sent before and does not say any more
                    $this->removeWebmentionAnnotations($source, $kept);
                    $after = is_array($this->annotations) ? $this->annotations : [];
                    if (self::annotationValues($before) === self::annotationValues($after)) {
                        // what the source says is what is stored: nothing is saved, announced or sent on (the annotations keep the keys they had)
                        $this->annotations = $before;

                        return $return;
                    }
                    $this->saveAnnotations();
                    foreach ($after as $subtype => $list) {
                        foreach (is_array($list) ? $list : [] as $key => $annotation) {
                            if (!isset($before[$subtype][$key]) || $before[$subtype][$key] !== $annotation) {
                                \Idno\Core\Idno::site()->events()->triggerEvent('annotation/add/' . $subtype, array('annotation' => $annotation, 'object' => $this));
                            }
                        }
                    }

                    if ($return && $this->isReply()) {
                        if ($reply_urls = $this->getReplyToURLs()) {
                            foreach ($reply_urls as $reply_url) {
                                // through the queue: the post this one answers is another server's, and nobody waits for it
                                \Idno\Core\Idno::site()->queue()->enqueue('default', 'webmention/send', ['source' => $this->getDisplayURL(), 'target' => $reply_url]);
                            }
                        }
                    }
                }
            }

            return $return;
        }

        /**
         * The annotations as what they say, without the keys they are stored under (a webmention that is sent again is stored under a key of its own):
         * the values of each kind, in a fixed order.
         *
         * @param array $annotations The annotations, by kind
         * @return array<string, list<string>> The annotations of each kind as sorted JSON text, sorted by kind; kinds with none are left out
         */
        private static function annotationValues($annotations)
        {
            $values = [];
            foreach (is_array($annotations) ? $annotations : [] as $subtype => $list) {
                $each = [];
                foreach (is_array($list) ? $list : [] as $annotation) {
                    $each[] = (string) json_encode($annotation);
                }
                sort($each);
                if ($each !== []) {
                    $values[(string) $subtype] = $each;
                }
            }
            ksort($values);

            return $values;
        }

        /**
         * The time of the annotation a webmention stored for this address, null when there is none.
         *
         * @param array  $annotations The annotations, by kind
         * @param string $permalink The address the sending page gives itself
         * @return int|null The annotation's time, or null when no webmention stored one for this address
         */
        private function storedWebmentionTime($annotations, $permalink)
        {
            foreach (is_array($annotations) ? $annotations : [] as $list) {
                foreach (is_array($list) ? $list : [] as $key => $annotation) {
                    if (is_array($annotation) && empty($annotation['made_here']) && ($annotation['permalink'] ?? null) === $permalink && (string) $key !== $permalink) {
                        return (int) ($annotation['time'] ?? 0) ?: null;
                    }
                }
            }

            return null;
        }

        /**
         * Removes the annotations the page at $source sent as webmentions and no other: never an annotation made here and never another page's. An
         * annotation stored with the page that sent it (`webmention_source`) is that page's alone; one stored before that was recorded belongs to the page
         * whose address is its `permalink`.
         *
         * @param string   $source The webmention's source URL
         * @param string[] $keep   Keys of annotations to leave
         * @return bool Whether any was removed
         */
        function removeWebmentionAnnotations($source, array $keep = [])
        {
            $removed = false;
            if (!empty($this->annotations) && is_array($this->annotations)) {
                $annotations = $this->annotations;
                foreach ($annotations as $subtype => $list) {
                    foreach (is_array($list) ? $list : [] as $key => $stored) {
                        if (!is_array($stored) || !empty($stored['made_here']) || !isset($stored['permalink']) || (string)$key === $stored['permalink'] || in_array((string) $key, $keep, true)) {
                            continue;
                        }
                        $theirs = isset($stored['webmention_source']) && is_string($stored['webmention_source']) && $stored['webmention_source'] !== ''
                            ? $stored['webmention_source'] === $source
                            : $stored['permalink'] === $source || $stored['permalink'] === self::cleanAnnotationAddress($source);
                        if ($theirs) {
                            unset($annotations[$subtype][$key]);
                            $removed = true;
                        }
                    }
                }
                $this->annotations = $annotations;
            }

            return $removed;
        }

        /**
         * An address as an annotation stores it (an http or https address with no bytes outside ASCII and no tags), or an empty string.
         *
         * @param mixed $url The address to clean
         * @return string The cleaned address, or an empty string when it is not a usable http or https address
         */
        private static function cleanAnnotationAddress($url)
        {
            return \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var(is_string($url) ? $url : '', FILTER_SANITIZE_URL)));
        }

        /**
         * Is an annotation that another page sent as a webmention known by this address?
         *
         * @param string $permalink The address an annotation names as its page
         * @param string $source The page that is sending now
         * @return bool True when a webmention annotation stored under that address came from another page than the one sending now
         */
        private function isAnnotationAddressOfAnotherSource($permalink, $source)
        {
            foreach (is_array($this->annotations) ? $this->annotations : [] as $list) {
                foreach (is_array($list) ? $list : [] as $stored) {
                    if (is_array($stored) && empty($stored['made_here']) && ($stored['permalink'] ?? null) === $permalink
                        && !empty($stored['webmention_source']) && $stored['webmention_source'] !== $source
                    ) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Removes the annotation stored under exactly this key, and no other. A key is held by one annotation among all the kinds (a new annotation never takes
         * one); a key an earlier release stored under two kinds names no one annotation, so nothing is removed unless the kind is given.
         *
         * @param string $key The key the annotation is stored under
         * @param string|null $subtype The kind the annotation is of (`like`, `reply`, ...): only that kind is looked in
         * @return bool True when an annotation was removed
         */
        function removeAnnotationByKey($key, $subtype = null)
        {
            if (!empty($this->annotations) && is_array($this->annotations)) {
                $annotations = $this->annotations;
                $held = [];
                foreach ($annotations as $kind => $list) {
                    if (($subtype === null || (string) $kind === (string) $subtype) && is_array($list) && array_key_exists($key, $list)) {
                        $held[] = $kind;
                    }
                }
                if (count($held) === 1) {
                    unset($annotations[$held[0]][$key]);
                    $this->annotations = $annotations;

                    return true;
                }
            }

            return false;
        }

        /**
         * Removes the annotation with the URL $annotation_url from this entity. The entity is not saved.
         * The address is matched against the annotation's key, then the address of the page that sent it,
         * then the address it is shown at, and an address several annotations share removes none.
         * @param string $annotation_url Annotation URL to remove
         * @return bool Whether one annotation was removed
         */
        function removeAnnotation($annotation_url)
        {
            if (empty($this->annotations) || !is_array($this->annotations) || !is_string($annotation_url) || $annotation_url === '') {
                return false;
            }
            $annotations = $this->annotations;
            // by the key the annotation is stored under, or the address that names it (an annotation stored before keys were ids is under its address)
            if (($stored = $this->annotationKeyFor($annotation_url)) !== null) {
                foreach ($annotations as $subtype => $array) {
                    if (is_array($array) && array_key_exists($stored, $array)) {
                        unset($annotations[$subtype][$stored]);
                        $this->annotations = $annotations;

                        return true;
                    }
                }
            }
            // by the address of the page that sent it, or by the address it is shown at now (an annotation made while the post had another address holds that
            // one, and the page prints this post's own): only when the address names ONE annotation, never to pick one of several that share it
            foreach (['direct', 'canonical'] as $how) {
                $found = [];
                foreach ($annotations as $subtype => $array) {
                    foreach (is_array($array) ? $array : [] as $local_url => $properties) {
                        if (!isset($properties['permalink']) || !is_string($properties['permalink'])) {
                            continue;
                        }
                        $address = $how === 'direct' ? $properties['permalink'] : ($properties['permalink'] !== $this->canonicalAnnotationAddress($properties['permalink']) ? $this->canonicalAnnotationAddress($properties['permalink']) : null);
                        if ($address === $annotation_url) {
                            $found[] = [$subtype, $local_url];
                        }
                    }
                }
                if (count($found) === 1) {
                    unset($annotations[$found[0][0]][$found[0][1]]);
                    $this->annotations = $annotations;

                    return true;
                }
                if ($found !== []) {
                    return false;
                }
            }

            return false;
        }

        /**
         * Turns one h-entry into a mention for addWebmentions(): its text (cleaned of unsafe markup, from
         * the content, else the summary, else the name), its date (now, if it gives none), its addresses, and
         * its kind (reply, like, share, RSVP, or plain mention) judged by whether it names $target.
         *
         * @param array $item h-entry to interpret
         * @param array $author h-card for the author of $item
         * @param array $mentions The mentions found so far, with `owner` and `mentions`
         * @param string $source The page that sent the webmention
         * @param string $target The address on this site it names
         * @param string $title The title of the source page
         * @return array the modified mentions array
         */
        function addWebmentionItem($item, $author, $mentions, $source, $target, $title = '')
        {
            if ($author) {
                $mentions['owner'] = $this->parseHCard($author);
            }

            if ($item) {
                $mention = array();
                if (!empty($item['properties'])) {
                    if (!empty($item['properties']['content'])) {
                        $mention['content'] = '';
                        if (is_array($item['properties']['content'])) {
                            foreach ($item['properties']['content'] as $content) {
                                if (is_string($content)) {
                                    $parsed_content = \Idno\Core\Idno::site()->template()->sanitize_html($content);
                                } else if (is_array($content) && !empty($content['value'])) {
                                    $parsed_content = \Idno\Core\Idno::site()->template()->sanitize_html($content['value']);
                                } else {
                                    continue;
                                }
                                if (!empty($parsed_content) && !substr_count($mention['content'], $parsed_content)) {
                                    $mention['content'] .= $parsed_content;
                                }
                            }
                        } else if (is_string($item['properties']['content'])) {
                            $mention['content'] = \Idno\Core\Idno::site()->template()->sanitize_html($item['properties']['content']);
                        }
                    } else if (!empty($item['properties']['summary'])) {
                        // mf2 properties are always arrays; filter to strings before imploding
                        $summaries = is_array($item['properties']['summary'])
                            ? array_filter($item['properties']['summary'], 'is_string')
                            : [];
                        $mention['content'] = \Idno\Core\Idno::site()->template()->sanitize_html(implode(' ', $summaries));
                    } else if (!empty($item['properties']['name'])) {
                        $names = is_array($item['properties']['name'])
                            ? array_filter($item['properties']['name'], 'is_string')
                            : [];
                        $mention['content'] = \Idno\Core\Idno::site()->template()->sanitize_html(implode(' ', $names));
                    }
                    if (!empty($item['properties']['published'])) {
                        $mention['created'] = strtotime($item['properties']['published'][0]);
                    }
                    if (empty($mention['created'])) {
                        $mention['created'] = time();
                    }
                    if (!empty($item['properties']['url'])) {
                        $urls = static::getStringURLs($item['properties']['url'], false);
                        if (!empty($item['properties']['uid'])) {
                            $uids = static::getStringURLs($item['properties']['uid'], false);
                            $mention['url'] = array_values(array_intersect($uids, $urls));
                        }
                        if (empty($mention['url'])) {
                            $mention['url'] = $urls;
                        }
                    }

                    // Default mention type and fields
                    $mention['type'] = 'mention';
                    $mention['fields'] = [];

                    // Iterate through the potential webmention types, starting with 'reply'
                    if (!empty($item['properties']['in-reply-to']) && is_array($item['properties']['in-reply-to'])) {
                        if (in_array($target, static::getStringURLs($item['properties']['in-reply-to']))) {
                            $mention['type'] = 'reply';
                        }
                    }
                    if (!empty($item['properties']['like-of']) && is_array($item['properties']['like-of'])) {
                        if (in_array($target, static::getStringURLs($item['properties']['like-of']))) {
                            $mention['type'] = 'like';
                        }
                    }
                    if (!empty($item['properties']['rsvp']) && is_array($item['properties']['rsvp'])) {
                        $mention['type'] = 'rsvp';
                        $mention['fields']['rsvp'] = implode(' ', $item['properties']['rsvp']);
                    }
                    foreach (array('share', 'repost-of') as $verb) {
                        if (!empty($item['properties'][$verb]) && is_array($item['properties'][$verb])) {
                            if (in_array($target, static::getStringURLs($item['properties'][$verb]))) {
                                $mention['type'] = 'share';
                            }
                        }
                    }
                }
                if (empty($mention['content'])) {
                    $mention['content'] = '';
                }
                $mention['title'] = $title;
                if (!empty($mention['type'])) {
                    $mentions['mentions'][] = $mention;
                }

            }

            return $mentions;
        }

        /**
         * Reduces a Microformats 2 h-card to the name, URL and photo of its owner. The photo comes back as a proxied square image.
         *
         * @param array $hcard A parsed h-card, with its values under `properties`
         * @return array The keys `name`, `url` and `photo` that the h-card had, as text; empty when it had none
         */
        private function parseHCard($hcard)
        {
            $owner = [];
            if (!empty($hcard['properties']['name'])) {
                $name = $hcard['properties']['name'][0];
                $owner['name'] = is_string($name) ? $name : '';
            }
            if (!empty($hcard['properties']['url'])) {
                $url = $hcard['properties']['url'][0];
                // Handle h-cite-style nested objects
                if (is_array($url) && !empty($url['properties']['url'][0])) {
                    $url = $url['properties']['url'][0];
                }
                $owner['url'] = is_string($url) ? $url : '';
            }
            if (!empty($hcard['properties']['photo'])) {
                $photo = $hcard['properties']['photo'][0];
                // mf2 photo values can be objects with 'value' and 'alt' keys
                if (is_array($photo) && !empty($photo['value'])) {
                    $photo = $photo['value'];
                }
                if (is_string($photo)) {
                    $owner['photo'] = \Idno\Core\Idno::site()->template()->getProxiedImageUrl($photo, 300, 'square');
                }
            }

            return $owner;
        }

        /**
         * Adds an annotation (a like, reply, share, RSVP, mention, or comment) to the entity.
         *
         * Addresses must be http or https, and markup is removed from names and titles. An annotation
         * already stored for the same page is replaced instead of added again. The `annotation/save` event
         * runs first and a listener can refuse the annotation. The result is kept in memory and saved,
         * unless $persist is false.
         *
         * @param string $subtype Annotation subtype. 'comment' etc.
         * @param string $owner_name Name of the annotation's owner
         * @param string $owner_url Annotation owner's URL
         * @param string $owner_image Annotation owner's image, if one exists (include a blank string otherwise)
         * @param string $content Content of the annotation
         * @param string|null $annotation_url If included, the existing URL of this annotation
         * @param int $time The UNIX timestamp associated with this annotation (if set to 0, as is default, will be current time)
         * @param string $title The title associated with this annotation (blank by default)
         * @param array $extra_fields Any extra fields and values that should be stored on the annotation object
         * @param bool $send_notification Not used: notifications have been removed
         * @param bool $made_here True only for an annotation this site makes for a member (the post page's like or reply, Micropub, an import): it is stored with the mark `made_here`, which a webmention can never replace and which the author's right to delete rests on
         * @param bool $persist Save the annotations now (default); a caller that passes false saves them itself
         * @param string|null $key Set to the key the annotation was stored under (the address it is known by on this site)
         * @return bool Depending on success
         */
        function addAnnotation($subtype, $owner_name, $owner_url, $owner_image, $content, $annotation_url = null, $time = null, $title = '', $extra_fields = [], $send_notification = true, $made_here = false, $persist = true, &$key = null)
        {
            // These are printed as the addresses of links and images, and may come from
            // another site: keep them only if they are http or https addresses.
            $owner_url = \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var($owner_url, FILTER_SANITIZE_URL)));
            $owner_image = \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var($owner_image, FILTER_SANITIZE_URL)));
            $annotation_url = \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var($annotation_url, FILTER_SANITIZE_URL)));
            $owner_name = strip_tags($owner_name);
            $title = strip_tags($title);

            if (empty($subtype)) return false;
            // The page that sent this annotation as a webmention, if one did: never recorded for an annotation made here
            $source = '';
            if (is_array($extra_fields) && isset($extra_fields['webmention_source'])) {
                $source = is_string($extra_fields['webmention_source']) && !$made_here ? \Idno\Core\UrlValidator::httpUrl($extra_fields['webmention_source']) : '';
                if ($source === '') {
                    unset($extra_fields['webmention_source']);
                } else {
                    $extra_fields['webmention_source'] = $source;
                }
            }
            // The member an annotation made here is by: the one the caller names, who is the signed-in member or the holder of the access token that made it
            // (the post page's like and reply, Micropub). Never found from an address a request supplies, and never from a field a remote page can supply
            // (`made_here` is the caller's to give, and a webmention is never made here).
            $owner = null;
            if ($made_here) {
                $given = is_array($extra_fields) ? ($extra_fields['owner_id'] ?? null) : null;
                if (is_string($given) && $given !== '') {
                    $found = \Idno\Entities\User::getByID($given);
                    $owner = $found instanceof \Idno\Entities\User && !$found instanceof \Idno\Entities\RemoteUser ? $found : null;
                }
            }
            if (is_array($extra_fields)) {
                unset($extra_fields['owner_id']);
            }
            // (an annotation with no address of its own is known by the address it has on this post, made from its key when it is drawn)
            $post_existed = false;
            $existing_annotations = is_array($this->annotations) && is_array($this->annotations[$subtype] ?? null) ? $this->annotations[$subtype] : [];
            if ($existing_annotations) {
                foreach ($existing_annotations as $existing_local_url => $existing_annotation) {
                    if (!is_array($existing_annotation)) {
                        continue;
                    }
                    // an annotation made here is never replaced by another: a webmention is known by its own address, which is never the site's
                    if (!empty($existing_annotation['made_here']) || (!isset($existing_annotation['made_here']) && $existing_annotation['permalink'] == $existing_local_url)) {
                        continue;
                    }
                    // one stored with the page that sent it is replaced by that page only; one stored before the page was recorded, by the same address
                    if (!empty($existing_annotation['webmention_source'])) {
                        $same = $source !== '' && $existing_annotation['webmention_source'] === $source;
                    } else {
                        $same = $annotation_url !== '' && $existing_annotation['permalink'] == $annotation_url;
                    }
                    if ($same) {
                        $local_url = $existing_local_url;
                        $post_existed = true;
                    }
                }
            }
            if (empty($local_url)) {
                // The key of an annotation is its own id, not an address: the address it has is made from the post's when it is drawn, so it follows the post
                // when the site moves (a key is random, so two annotations with the same words made in one second are two annotations, of one kind or of two: a key names one
                // annotation among all the kinds, because a key is looked up in every kind, so the second never takes the first's key)
                do {
                    $local_url = bin2hex(random_bytes(16));
                } while ($this->getAnnotation($local_url) !== false);
            }
            if (empty($time)) {
                $time = time();
            } else {
                $time = (int)$time;
            }
            $annotation = array('permalink' => $annotation_url, 'owner_name' => $owner_name, 'owner_url' => $owner_url, 'owner_image' => $owner_image, 'content' => $content, 'time' => $time, 'title' => $title);
            $annotations = $this->annotations;
            if (empty($annotations)) {
                $annotations = array();
            }
            if (empty($annotations[$subtype])) {
                $annotations[$subtype] = array();
            }

            // Ask whether it's ok to save this annotation (allows filtering)
            if (!\Idno\Core\Idno::site()->events()->triggerEvent('annotation/save', array('annotation' => $annotation, 'object' => $this))) {
                return false; // Something prevented the annotation from being saved.
            }

            // Add extra fields
            if (!empty($extra_fields)) {
                foreach ($extra_fields as $extra_field_name => $extra_field_value) {
                    $annotation[$extra_field_name] = $extra_field_value;
                }
            }
            // the mark is the caller's to give, never a field a remote page supplied
            $annotation['made_here'] = (bool)$made_here;

            // A member's own annotation is stored with the member's id; their address, name's picture and the rest are made from the member when it is drawn
            // (the name stays as a fallback, for the day the member is gone). What a listener of the annotation's events gets is what is drawn.
            $stored = $annotation;
            if ($owner !== null) {
                unset($stored['owner_url'], $stored['owner_image']);
                $stored['owner_id'] = (string) $owner->getID();
                $annotation['owner_id'] = $stored['owner_id'];
                $annotation['owner_url'] = $owner->getURL();
                $annotation['owner_image'] = $owner->getIcon();
            }

            $annotations[$subtype][$local_url] = $stored;
            $this->annotations = $annotations;
            $key = (string) $local_url;
            if (!$persist) {
                // (the caller saves, and announces the annotation, when what it did changed something)
                return true;
            }
            $this->saveAnnotations();

            \Idno\Core\Idno::site()->events()->triggerEvent('annotation/add/' . $subtype, array('annotation' => $annotation, 'object' => $this));

            return true;
        }

        /**
         * The local member whose profile address this is (`/profile/<handle>` of the site, under any address it has had), or null: no other address, no remote
         * member, and no closed account names one.
         *
         * @param string $address An address that may be a member's profile
         * @return \Idno\Entities\User|null The member, or null when no local, open account has this profile address
         */
        static function memberOfProfileAddress($address)
        {
            if (!is_string($address) || $address === '' || !self::isLocalAddress($address)) {
                return null;
            }
            $user = \Idno\Entities\User::getByProfileURL($address);
            if (!$user instanceof \Idno\Entities\User || $user instanceof \Idno\Entities\RemoteUser || $user->isClosed()) {
                return null;
            }
            // the profile, not another address the site gives the member (the actor, the id other servers hold)
            $profile = rtrim((string) strtok($address, '?#'), '/');
            if (!str_ends_with($profile, '/profile/' . $user->getHandle())) {
                return null;
            }

            return $user;
        }

        /**
         * The id of the page anchor of an annotation on its post's page: `annotation-<id>`. A comment's link is that anchor on its post, `<post address>#annotation-<id>`.
         *
         * @param string $local_url The annotation's key (a bare id, or the address it is stored under)
         * @return string The anchor id, `annotation-` and the key's last path segment cleaned to letters, digits, hyphens and underscores
         */
        static function annotationAnchor($local_url)
        {
            return 'annotation-' . preg_replace('/[^A-Za-z0-9_-]/', '', basename((string) parse_url((string) $local_url, PHP_URL_PATH)));
        }

        /**
         * Put back an annotation that was taken out with removeAnnotation(), under the key it had and with the data it had. Nothing is announced: no event
         * is triggered and nobody is notified. The caller saves the entity.
         *
         * @param  string $subtype    The kind of annotation, eg 'reply'
         * @param  string $key        The key the annotation was stored under (annotationKeyFor() gives it before the annotation is removed): its id, or an address ending in `/annotations/<id>`
         * @param  array  $annotation The annotation as getAnnotation() returned it
         * @return bool False if the key is not an annotation's, or the annotation is there
         */
        function restoreAnnotation($subtype, $key, array $annotation)
        {
            if (!is_string($subtype) || $subtype === '' || !is_string($key) || $key === '' || self::annotationIdOf($key) === null) {
                return false;
            }
            if (preg_match('#^(?:[A-Za-z0-9_-]+|https?://[^\s"<>]+/annotations/[A-Za-z0-9-]+)$#', $key) !== 1) {
                return false;
            }
            // (an address is kept as it is: an annotation made while the post had another address is stored under that one)
            if ($this->getAnnotation($key) || $this->annotationKeyFor($key) !== null) {
                return false;
            }
            $annotations = $this->annotations;
            if (empty($annotations) || !is_array($annotations)) {
                $annotations = [];
            }
            if (empty($annotations[$subtype]) || !is_array($annotations[$subtype])) {
                $annotations[$subtype] = [];
            }
            $annotations[$subtype][$key] = $annotation;
            $this->annotations = $annotations;

            return true;
        }

        /**
         * The id an annotation is known by: a key that is no address is its own id, and an address of one ends in `/annotations/<id>`.
         *
         * @param mixed $key An annotation's key, or the address it is known by
         * @return string|null The id, or null when the key is empty, is not text or a number, or is an address that does not
         *                     end in `/annotations/<id>`
         */
        static function annotationIdOf($key)
        {
            if (!is_string($key) && !is_int($key)) {
                return null;
            }
            $key = (string) $key;
            if ($key === '') {
                return null;
            }
            if (!str_contains($key, '/')) {
                return $key;
            }

            return preg_match('#/annotations/([A-Za-z0-9\-]+)/?$#', $key, $matches) === 1 ? $matches[1] : null;
        }

        /**
         * The key this post stores an annotation under, from the key itself or from an address that names it: the stored key when there is one exactly, else
         * the one with the same id (an annotation stored before keys were ids is under an address, which may be one the site no longer has).
         *
         * @param mixed $address A key, or the address of an annotation
         * @return string|null The key the annotation is stored under, or null when this post has none like it
         */
        function annotationKeyFor($address)
        {
            if ((!is_string($address) && !is_int($address)) || (string) $address === '' || empty($this->annotations) || !is_array($this->annotations)) {
                return null;
            }
            $address = (string) $address;
            foreach ($this->annotations as $list) {
                if (is_array($list) && array_key_exists($address, $list)) {
                    return $address;
                }
            }
            $id = self::annotationIdOf($address);
            if ($id === null || !$this->isAnnotationAddressOfThisPost($address, $id)) {
                return null;
            }
            foreach ($this->annotations as $list) {
                foreach (is_array($list) ? array_keys($list) : [] as $stored) {
                    if (self::annotationIdOf($stored) === $id && $this->isAnnotationAddressOfThisPost((string) $stored, $id)) {
                        return (string) $stored;
                    }
                }
            }

            return null;
        }

        /**
         * Whether a key or an address names an annotation of THIS post: a bare id does; an address does when it is this post's own, in whatever layout it had.
         * (The same id on another post's address is another post's annotation.)
         *
         * @param string $address A bare annotation id, or an address that names an annotation
         * @param string $id The annotation's id, which the address must end with
         * @return bool True when the key or address names an annotation of this post
         */
        private function isAnnotationAddressOfThisPost($address, $id)
        {
            if (!str_contains($address, '/')) {
                return true;
            }
            // an address the site had before (either scheme) is the same address under the one it has now; one of another site is not this post's
            $path = \Idno\Core\Idno::container()->get(\Idno\Legacy\LegacyIdentityAddresses::class)->current()->pathOn($address);
            if ($path === null) {
                return false;
            }
            $base = \Idno\Core\Idno::site()->config()->getURL();

            return $this->canonicalAnnotationAddress($base . ltrim($path, '/')) === $this->getURL() . '/annotations/' . $id;
        }

        /**
         * Whether this annotation is one the site made for a member (the mark `made_here`; an annotation stored before the mark existed counts when its
         * `permalink` is the key it is stored under, the address the site invented).
         *
         * @param array  $annotation The stored annotation
         * @param string $key        The key it is stored under
         * @return bool True when the site made the annotation for a member
         */
        private static function isMadeHere($annotation, $key)
        {
            // (a comment made here before the mark existed is told by its permalink being its key: upgraded comments rely on this)
            return array_key_exists('made_here', $annotation) ? !empty($annotation['made_here']) : (($annotation['permalink'] ?? null) === (string) $key);
        }

        /**
         * Has the specified user annotated this entity with an annotation of this kind (a like, say)?
         * With no address, it asks about the signed-in member, matching by member id; with an address, it
         * matches an annotation by an author with that profile address.
         * @param string $subtype The kind of annotation, eg 'like'
         * @param string|false $owner_url The author's profile address, or false for the signed-in member
         * @return bool Always false when no address is given and nobody is signed in
         */
        function hasAnnotated($subtype, $owner_url = false)
        {
            $user = $owner_url ? null : Idno::site()->session()->currentUser();
            if (!$owner_url && !$user) {
                return false;
            }
            if (!empty($this->annotations) && is_array($this->annotations) && !empty($this->annotations[$subtype]) && is_array($this->annotations[$subtype])) {
                foreach ($this->annotations[$subtype] as $key => $annotation) {
                    if (!is_array($annotation)) {
                        continue;
                    }
                    if ($user) {
                        // A member's own annotation names the member by id. A remote page that names the member's profile address as its author is not the
                        // member: only an annotation the site made, and stored before annotations named their author by id, is matched by that address.
                        if (!empty($annotation['owner_id'])) {
                            if ((string) $annotation['owner_id'] === (string) $user->getID()) {
                                return true;
                            }
                        } elseif (self::isMadeHere($annotation, $key) && self::isLegacyAuthor($annotation, $user)) {
                            return true;
                        }
                    } elseif (empty($annotation['owner_id']) && ($annotation['owner_url'] ?? null) == $owner_url) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Determines whether the current user can edit (and so delete) the specified annotation: they can
         * edit the post, or they wrote the annotation here.
         *
         * @param array|string $annotation The key or address of the annotation, or the annotation
         * @return bool True when the current user may edit the post or wrote the annotation
         */
        function canEditAnnotation($annotation)
        {
            if ($this->canEdit()) {
                return true;
            }

            return $this->isAnnotationAuthor($annotation);
        }

        /**
         * Whether the logged-in member wrote the annotation on this site: whether `authoredAnnotationKey()` finds one, that is an annotation the site
         * made for the member (it carries the mark `made_here`) and records the member's id (`owner_id`). A webmention is never made here, whatever profile
         * its h-card names: no remote party can name a member as an author.
         *
         * @param array|string $annotation The key the annotation is stored under (or its address as shown), or the annotation
         * @return bool True when the signed-in member wrote the annotation on this site
         */
        function isAnnotationAuthor($annotation)
        {
            return $this->authoredAnnotationKey($annotation) !== null;
        }

        /**
         * The key of the annotation the logged-in member wrote, or null: the member is the author of an annotation THIS SITE made for them (it carries the mark
         * `made_here`, which only the site's own paths set: a member's like or reply on the post page, Micropub, an import) and that records the member's id
         * (`owner_id`): the id alone decides, whatever address the site has. An annotation with no `owner_id` (stored by an earlier release, and not matched to a
         * member by the upgrade) is the member's only when it was made here and its `owner_url` is the member's profile address now. A webmention is never made
         * here, whatever profile its h-card names. An annotation stored before the mark existed has none: it counts as made here when its `permalink` is the key
         * it is stored under (the address the site invents), which a remote page could have written itself before webmentions were refused such addresses, so
         * what such a forged record allows is only that the member whose profile it names may delete it.
         *
         * @param array|string $annotation The key the annotation is stored under (or its address as shown), or the annotation
         * @param string|null  $kind       Set to the kind (`like`, `reply`...) the annotation was judged in, which matters when an older release stored one key under two kinds
         * @return string|null The annotation's key, or null when the signed-in member did not write it
         */
        function authoredAnnotationKey($annotation, &$kind = null)
        {
            $user = \Idno\Core\Idno::site()->session()->currentUser();
            if (empty($user)) {
                return null;
            }
            if (is_array($annotation)) {
                $annotation = $annotation['permalink'] ?? '';
            }
            $key = $this->annotationKeyFor((string)$annotation);
            if ($key === null) {
                return null;
            }
            foreach ($this->annotations as $heldKind => $list) {
                if (!is_array($list) || !is_array($list[$key] ?? null)) {
                    continue;
                }
                $kind   = (string) $heldKind;
                $stored = $list[$key];
                if (!self::isMadeHere($stored, $key)) {
                    return null;
                }
                // An annotation the site made for a member names the member by id: the address a moved site no longer has, or a profile address a remote page
                // writes, decides nothing
                if (!empty($stored['owner_id'])) {
                    return (string) $stored['owner_id'] === (string) $user->getID() ? $key : null;
                }
                // One stored before annotations named their author by id (and the upgrade did not match to one member): the member whose profile address it
                // records. An annotation cannot be the work of an account that did not exist yet: a newcomer who has the handle (and so the profile address)
                // of a member that was deleted is not the author of that member's annotations
                return self::isLegacyAuthor($stored, $user) ? $key : null;
            }

            return null;
        }

        /**
         * Whether an annotation made here that names no member by id (stored before annotations did, and not matched to one member by the upgrade) is the work of
         * this member: it records the member's profile address now, and was written after the account existed (a newcomer who took the handle, and so the
         * profile address, of a deleted member is not that member).
         *
         * @param array                $annotation The stored annotation
         * @param \Idno\Entities\User $user       The signed-in member
         * @return bool True when the annotation records the member's profile address and was written after the account existed
         */
        private static function isLegacyAuthor($annotation, $user)
        {
            if (empty($annotation['owner_url']) || !isset($annotation['permalink']) || !is_string($annotation['owner_url'])) {
                return false;
            }
            $time = (int) ($annotation['time'] ?? 0);
            $born = (int) $user->created;
            if ($time > 0 && $born > 0 && $time < $born) {
                return false;
            }

            return $annotation['owner_url'] === $user->getURL();
        }

        /**
         * Retrieve the kind of an annotation (`like`, `reply`, ...) from its key or address
         * @param string $uuid The key the annotation is stored under, or an address that names it
         * @return string|false False when this entity has no such annotation
         */
        function getAnnotationSubtype($uuid)
        {
            $key = $this->annotationKeyFor($uuid);
            if ($key !== null) {
                foreach ($this->annotations as $subtype => $array) {
                    if (is_array($array) && isset($array[$key])) {
                        return $subtype;
                    }
                }
            }

            return false;
        }

        /**
         * Retrieve an annotation from its key or address
         * @param string $uuid The key the annotation is stored under, or an address that names it
         * @return array|false The annotation as stored; false when there is none, or its author is a member who is banned and hidden
         *                     (an administrator still gets it)
         */
        function getAnnotation($uuid)
        {
            $key = $this->annotationKeyFor($uuid);
            if ($key !== null) {
                foreach ($this->annotations as $subtype => $array) {
                    if (is_array($array) && isset($array[$key])) {
                        return $this->withoutHiddenMembersAnnotations([$key => $array[$key]]) === [] ? false : $array[$key];
                    }
                }
            }

            return false;
        }

        /**
         * Return all the annotations on this entity of a specific subtype. If there are no annotations of
         * this subtype, an empty array will be returned.
         *
         * The annotations are as a reader is shown them: those by a hidden banned member are left out and
         * each one's address is the one its post has now.
         *
         * @param string $subtype The type of annotation. eg, 'comment'
         * @param bool $rationalize Not used
         * @return array The annotations by key
         */
        function getAnnotations($subtype, $rationalize = true)
        {
            if (!empty($this->annotations) && is_array($this->annotations) && !empty($this->annotations[$subtype])) {
                return $this->withCanonicalAnnotationAddresses($this->withoutHiddenMembersAnnotations(self::rationalizeAnnotationSubArray($this->annotations[$subtype])));
            }

            return array();
        }

        /**
         * The address of one of this post's own annotations as the post has it now. A post's address has one layout
         * (`/YYYY/slug`), but an annotation made on a site that used another keeps the address the post had then
         * (`/YYYY/MM/slug/annotations/<id>`, as its key and as its permalink); the address of the same annotation now is
         * returned. Any other address (another site's, or this post's own) is returned as it was.
         *
         * @param string $address An annotation's address: its key or its permalink
         * @param string|null $base The site's address (default: the site's own)
         * @param string|null $own This entity's address (default: getURL())
         * @return string The address as the post has it now
         */
        function canonicalAnnotationAddress($address, $base = null, $own = null)
        {
            $address = (string)$address;
            $base    = $base ?? \Idno\Core\Idno::site()->config()->getURL();
            if ($base === '' || !str_starts_with($address, $base)) {
                return $address;
            }
            if (preg_match('#^[0-9]{4}/(?:[0-9]{2}/){1,2}([^/.]+)/annotations/([A-Za-z0-9\-]+)$#', substr($address, strlen($base)), $matches) !== 1) {
                return $address;
            }
            $own = $own ?? $this->getURL();
            if (basename((string)parse_url($own, PHP_URL_PATH)) !== $matches[1]) {
                return $address;
            }

            return $own . '/annotations/' . $matches[2];
        }

        /**
         * A list of annotations (the annotations of a kind, by the key they are stored under) with each one's own address
         * as the post has it now (see canonicalAnnotationAddress()). The keys are as stored, except a bare key (the id a comment is stored under now), which is
         * given as the address it stands for, `<post address>/annotations/<id>`, so a reader sees the key it always did.
         *
         * @param array $annotations The annotations of one kind, by key
         * @return array The annotations with each one's address as the post has it now
         */
        function withCanonicalAnnotationAddresses($annotations)
        {
            $base = \Idno\Core\Idno::site()->config()->getURL();
            $own  = $this->getURL();
            $drawn = [];
            foreach ($annotations as $key => $annotation) {
                if (!is_array($annotation)) {
                    $drawn[$key] = $annotation;
                    continue;
                }
                $madeHere = self::isMadeHere($annotation, (string) $key);
                $annotation = $this->annotationAuthorAsDrawn($annotation);
                $permalink = isset($annotation['permalink']) && is_string($annotation['permalink']) ? $annotation['permalink'] : '';
                if ($permalink !== '') {
                    $annotation['permalink'] = $permalink = $this->canonicalAnnotationAddress($permalink, $base, $own);
                }
                // An annotation of this post's own (made here, or with no address of its own) is at the address the post has now, under whatever address the
                // site had when it was made; a webmention is at the page that sent it
                $id = self::annotationIdOf($key);
                if ($id !== null && ($permalink === '' || ($madeHere && !str_starts_with($permalink, $base)))) {
                    $annotation['permalink'] = $own . '/annotations/' . $id;
                }
                // a bare key is drawn as the address it has (what every reader of the list has always been given as the key)
                $drawnKey = is_string($key) && !str_contains($key, '/') && $key !== '' ? $own . '/annotations/' . $key : $key;
                $drawn[$drawnKey] = $annotation;
            }

            return $drawn;
        }

        /**
         * An annotation a member made on this site, with its author as the member is now: the profile address, the name and the picture are made from the
         * member the annotation names by id (`owner_id`), so they follow the site when it moves and the member when they change. The name stored with the
         * annotation is what is drawn when the member is gone. Any other annotation is as it was stored.
         *
         * @param array $annotation The stored annotation
         * @return array The annotation, with the member's current address, name and picture when it names a member
         */
        private function annotationAuthorAsDrawn($annotation)
        {
            if (empty($annotation['owner_id']) || !is_string($annotation['owner_id'])) {
                return $annotation;
            }
            $member = \Idno\Common\Entity::getByIdCached($annotation['owner_id']);
            if ($member instanceof \Idno\Entities\User) {
                $annotation['owner_url'] = $member->getURL();
                $annotation['owner_name'] = $member->getTitle();
                $annotation['owner_image'] = $member->getIcon();
            } else {
                $annotation['owner_url'] = '';
                $annotation['owner_image'] = '';
            }

            // The annotation as it has always been drawn: its fields in their order, and no id (the id is what is stored, not what is published)
            $drawn = [];
            foreach (['permalink', 'owner_name', 'owner_url', 'owner_image', 'content', 'time', 'title'] as $field) {
                if (array_key_exists($field, $annotation)) {
                    $drawn[$field] = $annotation[$field];
                }
            }
            foreach ($annotation as $field => $value) {
                if ($field !== 'owner_id' && !array_key_exists($field, $drawn)) {
                    $drawn[$field] = $value;
                }
            }

            return $drawn;
        }

        /**
         * Retrieves all annotations associated with this object, as an array for each kind, with those by a
         * banned member who is hidden left out (an administrator sees them)
         *
         * @return array<string, array> The visible annotations, by kind; empty when there are none
         */
        function getAllAnnotations()
        {
            if (!empty($this->annotations) && is_array($this->annotations)) {
                return array_map(fn ($list) => is_array($list) ? $this->withoutHiddenMembersAnnotations($list) : $list, $this->annotations);
            }

            return array();
        }

        /**
         * Count the number of annotations of a particular subtype this entity has, not counting those by a
         * hidden banned member
         *
         * @param string $subtype Annotation type (eg 'comment')
         * @return int The number of annotations of that kind that are shown
         */
        function countAnnotations($subtype)
        {
            if (!empty($this->annotations) && is_array($this->annotations) && !empty($this->annotations[$subtype])) {
                return is_array($this->annotations[$subtype]) ? count($this->withoutHiddenMembersAnnotations($this->annotations[$subtype])) : count($this->annotations[$subtype]);
            }

            return 0;
        }

        /**
         * The annotations that a viewer may be shown: those a member made who is banned with their profile hidden (see User::isHiddenByBan()) are left out for
         * everyone but an administrator, as that member's posts and profile are. They stay stored, so lifting the ban brings them back. Annotations that
         * came from other sites (webmentions) name no member and are not touched; the check costs nothing for a post that has none by a member.
         *
         * @param  array $annotations One subtype's annotations
         * @return array The annotations that may be shown
         */
        private function withoutHiddenMembersAnnotations($annotations)
        {
            if (!is_array($annotations)) {
                return $annotations;
            }
            $admin = null;
            foreach ($annotations as $key => $annotation) {
                $owner = is_array($annotation) ? ($annotation['owner_id'] ?? null) : null;
                if (!is_string($owner) || $owner === '') {
                    continue;
                }
                $admin = $admin ?? (bool) \Idno\Core\Idno::site()->session()->isAdmin();
                if ($admin) {
                    return $annotations;
                }
                if (self::memberIsHiddenByBan($owner)) {
                    unset($annotations[$key]);
                }
            }

            return $annotations;
        }

        /**
         * Whether the member with this record id is banned together with everything they posted, whoever asks (the answer is kept with the entity cache,
         * and a save of the member drops it).
         *
         * @param string $id The member's record id
         * @return bool True when the member is banned with their posts hidden
         */
        private static function memberIsHiddenByBan($id)
        {
            $key = '!' . $id;
            if (array_key_exists($key, self::$entity_cache)) {
                return self::$entity_cache[$key] === true;
            }
            $db = \Idno\Core\Idno::site()->db();
            $before = $db->setIgnoreAccess(true);
            try {
                $member = \Idno\Entities\User::getByID($id);
            } finally {
                $db->setIgnoreAccess($before);
            }
            $hidden = $member instanceof \Idno\Entities\User && $member->isHiddenByBan();
            self::$entity_cache[$key] = $hidden;

            return $hidden;
        }

        /**
         * Rationalize annotations by updating author details for annotations when authors are local users.
         * It calls rationalizeAnnotations(), which currently returns the list unchanged.
         */
        function setLocalAuthorsForAnnotations()
        {
            $this->annotations = self::rationalizeAnnotations($this->annotations);
        }

        /**
         * Meant to update author details for annotations whose authors are local users, for each kind of
         * annotation. It calls rationalizeAnnotationSubArray() on each kind but does not keep the result,
         * so the array it returns is the one it was given.
         * @param array $annotations_array The annotations, by kind
         * @return array The array as it was given
         */
        static function rationalizeAnnotations($annotations_array)
        {
            if (!empty($annotations_array)) {
                foreach ($annotations_array as $annotation_type_key => $annotation_type) {
                    $annotation_type = self::rationalizeAnnotationSubArray($annotation_type);
                }
            }
            return $annotations_array;
        }

        /**
         * Rationalize a subsection of an annotations array (eg for replies, likes, etc) so internal user names,
         * icons, etc are up to date. Only annotations the site made for a member are touched, and those that
         * name the member by id are drawn from the member elsewhere.
         * @param array $annotations_sub_array One kind's annotations, by key
         * @return array The annotations, with the details of local members brought up to date
         */
        static function rationalizeAnnotationSubArray($annotations_sub_array)
        {
            foreach ($annotations_sub_array as $annotations_sub_array_key => $annotation) {
                if (!empty($annotation['owner_id'])) {
                    continue; // drawn from the member it names (annotationAuthorAsDrawn())
                }
                // only what the site made for a member is drawn as the member is now: a page that sent an annotation can name any address as its author's
                if (!is_array($annotation) || !self::isMadeHere($annotation, (string) $annotations_sub_array_key)) {
                    continue;
                }
                if (self::isLocalAddress($annotation['owner_url'] ?? '')) {
                    if ($owner = self::getByAddress($annotation['owner_url'])) {
                        $annotations_sub_array[$annotations_sub_array_key]['owner_name'] = $owner->getTitle();
                        $annotations_sub_array[$annotations_sub_array_key]['owner_image'] = $owner->getIcon();
                    }
                }
            }
            return $annotations_sub_array;
        }

        /**
         * Retrieves a list of the profile addresses of annotation owners, one for each annotation (so a
         * member who annotated twice appears twice)
         * @param bool $local If set to true, only returns addresses of users who belong to this Idno site
         * @return array The profile addresses
         */
        function getAnnotationOwnerUUIDs($local = false)
        {
            $owners = array();
            if (!empty($this->annotations)) {
                foreach ($this->annotations as $annotation_type) {
                    if (!empty($annotation_type) && is_array($annotation_type)) {
                        // (as drawn: a member's own annotations name them by id, and their address is made from the member)
                        foreach ($this->withCanonicalAnnotationAddresses($annotation_type) as $annotation) {
                            if (!empty($annotation['owner_url'])) {
                                if ((parse_url($annotation['owner_url'], PHP_URL_HOST) == parse_url(\Idno\Core\Idno::site()->config()->getURL(), PHP_URL_HOST)) || !$local) {
                                    $owners[] = $annotation['owner_url'];
                                }
                            }
                        }
                    }
                }
            }

            return $owners;
        }

        /**
         * Lets `isset($entity['name'])` ask about an attribute. Note that it answers true when the attribute is
         * empty or missing, and false when it holds a value: the opposite of `isset()` on a property.
         *
         * @param mixed $offset The attribute's name
         * @return bool True when the attribute is empty or missing, false when it holds a value
         */
        function offsetExists(mixed $offset): bool
        {
            return empty($this->attributes[$offset]);
        }

        /**
         * Allows you to retrieve a property value as you would an array: `$entity['title']`. It raises a
         * warning and gives null for an attribute that was never set.
         *
         * @param mixed $offset The attribute's name
         * @return mixed The attribute's value
         */
        function offsetGet(mixed $offset): mixed
        {
            return $this->attributes[$offset];
        }

        /**
         * Allows you to set a property value as you would an array
         * @param mixed $offset The attribute's name
         * @param mixed $value  The value to store
         */
        function offsetSet(mixed $offset, mixed $value): void
        {
            $this->attributes[$offset] = $value;
        }

        /**
         * Allows you to unset a property value as you would an array
         * @param mixed $offset The attribute's name
         */
        function offsetUnset(mixed $offset): void
        {
            unset($this->attributes[$offset]);
        }

        /**
         * Retrieve this object's stored attributes: everything save() writes, except the class name
         * (see saveToArray()).
         *
         * @return array<string, mixed> The attributes, by name
         */
        function getAttributes()
        {
            return $this->attributes;
        }

    }

}
