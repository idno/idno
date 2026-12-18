<?php

/**
 * Base entity class
 *
 * This is designed to be inherited by anything that needs to be an
 * object in the idno system
 *
 * @package idno
 * @subpackage core
 */

namespace Idno\Common {

    use Idno\Core\Idno;
    use Idno\Core\Webmention;
    use Idno\Entities\User;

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

        // Store the entity's attributes
        private $attributes = array(
            'access' => 'PUBLIC' // All entites are public by default
        );

        /**
         * Overloading the entity constructor, in order to set the owner
         * to be the currently logged-in user if appropriate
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
         * @return true|false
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
         * @param mixed $value
         * @param array<int, class-string> $classes
         * @return string|null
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
         * Return the Universal Unique IDentifier for this object (which also
         * happens to be a URI for it).
         *
         * @return type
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
         * @return string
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
         * @param mixed $value
         * @return bool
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
         * @return int
         */
        static function count($search = array()): int
        {
            return \Idno\Core\Idno::site()->db()->countObjects(get_called_class(), $search);
        }

        /**
         * Count the number of objects of any class that we're allowed to see
         *
         * @param array $search
         * @return int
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
         * @return int
         */
        static function countFromX($class, $search = array()): int
        {
            return \Idno\Core\Idno::site()->db()->countObjects($class, $search);
        }

        /**
         * Retrieve a single record of the calling class with certain
         * characteristics, using the database getObjects call.
         *
         * @param array $search List of filter terms (default: none)
         * @param array $fields List of fields to return (default: all)
         * @return Entity|false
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
         * @param int $offset Number of items to skip (default: 0
         * @return array
         */

        static function get($search = array(), $fields = array(), $limit = 10, $offset = 0)
        {
            return \Idno\Core\Idno::site()->db()->getObjects(get_called_class(), $search, $fields, $limit, $offset, static::$retrieve_collection);
        }

        /**
         * Wrapper around a number of getBy.. methods.
         * This method will attempt to retrieve an entity a number of different ways, basically because I found myself
         * using IDs and UUIDs interchangably, which caused issues.
         * @param string|url $identifier
         * @return Entity|false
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
         * @param string $id
         * @return Entity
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
         * @return Entity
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
         * @param int $offset Number of items to skip (default: 0
         * @return array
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
         * @return array
         */
        static function getFromX($class, $search = array(), $fields = array(), $limit = 10, $offset = 0, $readGroups = [])
        {
            $result = \Idno\Core\Idno::site()->db()->getObjects($class, $search, $fields, $limit, $offset, static::$retrieve_collection, $readGroups);
            if (is_array($result)) $result = array_filter($result);

            return $result;
        }

        /**
         * Given a UUID of a remote entity, returns a native Entity object encapsulating it
         * @param $uuid
         * @return \Idno\Common\Entity
         */
        static function getRemote($uuid)
        {
            return false; // TODO: make this useful by parsing external mf2 and returning an appropriate entity object
        }

        /**
         * Retrieve a single record by a value a plugin stored: its record id, the public id it was published with, or an address the site gave it.
         *
         * @deprecated Records are known by their record id: use Entity::getByID(). An address becomes a record through `RecordResolver`.
         * @param string $uuid
         * @param bool $cached Retrieve a cached version if one exists.
         * @return bool|Entity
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
         * @param mixed $address
         * @return bool|Entity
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
         * @param string $id
         * @param bool $cached Retrieve a remembered version if there is one.
         * @return bool|Entity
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
         * @param Entity $entity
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
         * @param type $url
         * @return \Idno\Common\Entity|false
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
         * @param $uuid
         */
        static function invalidateCache($uuid)
        {
            if (is_string($uuid) && isset(self::$entity_cache[$uuid])) unset(self::$entity_cache[$uuid]);
            if (is_string($uuid)) unset(self::$entity_cache['!' . $uuid]);
        }

        /**
         * Determines whether the given address is one of this site's: on its address, or one it was served at before (the setting `previous_addresses`), in
         * either scheme and under the path the site is served from. It says nothing about whether the site has anything there.
         * @param $address
         * @return bool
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
         * @param $uuid
         * @return bool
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
         * @return string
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
         * @return string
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
         * @return bool|ContentType
         */
        function getContentType()
        {
            return \Idno\Common\ContentType::getContentTypeObjectFromClass($this->getClass());
        }

        /**
         * Retrieves a URL-friendly name of the content type associated with this clas
         * @return string
         */
        function getContentTypeCategorySlug()
        {
            if ($contentType = $this->getContentType()) {
                return $contentType->getCategoryTitleSlug();
            }

            return '';
        }

        /**
         * Overloading the entity property read function, so we
         * can simply check $entity->$foo for any non-empty value
         * of $foo for any property of this entity.
         */

        function &__get($name)
        {
            if (!isset($this->attributes[$name])) {
                $this->attributes[$name] = null;
            }

            return $this->attributes[$name];

        }

        /**
         * Overloading the entity property write function, so
         * we can simply set $entity->$foo = $bar for any
         * non-empty value of $foo for any property of this entity.
         */

        function __set($name, $value)
        {
            $this->attributes[$name] = $value;
        }

        /**
         * Overloading the entity property isset check, so that
         * isset($entity->property) and empty($entity->property)
         * work as expected.
         */

        function __isset($name)
        {
            if (!empty($this->attributes[$name])) return true;

            return false;
        }

        /**
         * Return the user that owns this entity
         *
         * @return \Idno\Entities\User
         */

        function getOwner()
        {
            if (!empty($this->owner)) {
                return \Idno\Core\db()->getObject($this->owner);
            }

            return false;
        }

        /**
         * Set the short description for this entity
         * @param string $title
         */

        function setTitle($title)
        {
            $this->title = $title;
        }

        /**
         * Retrieve a short description for this entity
         * @return string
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
         * @return string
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
         * @return unix timestamp
         */
        function getCreatedTime()
        {
            return $this->created;
        }

        /**
         * Return the published time of the entity.
         * @return DateTime::RFC3339
         */
        function getPublishedTime()
        {
            return date(\DateTime::RFC3339, $this->created);
        }

        /**
         * Return the created timestamp of the entity.
         * @return unix timestamp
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
         * @return string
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
         * Publishes this entity - either creating a new entry, or
         * overwriting the existing one. And then it will
         * syndicate the entity.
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
         * @return string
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
         * @return bool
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
         * @return bool
         */
        public function isModerated()
        {
            return in_array($this->moderation_status, [self::MODERATION_REMOVED, self::MODERATION_HIDDEN], true);
        }

        /**
         * Why this entity is taken down: MODERATION_REMOVED, MODERATION_HIDDEN, or an empty string when it is not.
         *
         * @return string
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
         * @return bool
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
         * @param string $user_id The UUID of the user to check (default: the currently logged-in user)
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
         * Return whether this object is in your ACLs.
         * @return bool: True if this object is in your ACLS, false if not (and by deduction, you're seeing this because you're an admin)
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
         * Saves this entity - either creating a new entry, or
         * overwriting the existing one.
         *
         * @param false $overrideAccess Set this to true to avoid checking write permissions before saving
         * @return false|\Idno\Core\id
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

            // A copy read before the moderators took this down (or put it back) must not undo them: what is stored wins, unless this very object was
            // taken down or put back by moderate() or unmoderate()
            if (!$this->keepStoredModeration($overrideAccess)) return false;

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
                    \Idno\Core\Idno::site()->events()->triggerEvent('updated', ['object' => $this, 'annotations_only' => $this->annotationsOnlySave]);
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
         * @param  bool $overrideAccess
         * @return bool False if the save must not go on
         */
        private function keepStoredModeration($overrideAccess)
        {
            if ($this->moderationChangedNotSaved || $this instanceof User || empty($this->_id)) {
                return true;
            }
            $stored = \Idno\Core\Idno::site()->db()->getRecord($this->_id);
            if (!is_array($stored)) {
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
         * Syndicate this content to third-party sites, if such plugins are installed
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
         * Remove this content from third-party sites, if it was syndicated in the first place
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
         * Retrieve the UUID of the owner of this object (if one exists)
         *
         * @return string | false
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
         * @return bool|null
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
         * @param string $slug
         * @param int $max_pieces The maximum number of words in the slug (default: 10)
         * @return bool|string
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
         * @param $slug
         * @param int $max_pieces The maximum number of words in the slug (default: 10)
         * @param int $max_chars The maximum number of characters in the slug (default: 255)
         * @param string $slug_extension a value to append on the end of the slug, in case of a prior duplicate
         * @return string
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
         * the sanitized slug on success
         * @param string $slug
         * @param int $max_pieces The maximum number of words in the slug (default: 10)
         * @param int $max_chars The maximum number of characters in the slug (default: 255)
         * @param string $slug_extension a value to append on the end of the slug, in case of a prior duplicate
         * @return bool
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
         * @param $slug
         * @return bool|Entity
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
         * Retrieve the Activity Streams object type identifier for this entity.
         * By default, idno entities are objects of type "article".
         *
         * @return string
         */

        function getActivityStreamsObjectType()
        {
            return 'entity';
        }

        /**
         * Attaches a file reference to this entity
         * @param  $file_wrapper
         * @param  $embeddable Will the file be embedded in a page?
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
         * @return array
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
         */
        private function showsItsFilesToEveryone(): bool
        {
            $status = $this->getPublishStatus();

            return $this->access === 'PUBLIC' && (empty($status) || $status === 'published');
        }

        /**
         * Delete any files associated with this entity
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
         * Delete a single attachment by its id
         * @param type $id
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
         * Returns an array of attachments to this entity.
         * @param bool $cdn Whether a file's address is moved to the site's `attachment_base_host`, when it has one (what a page shows). Pass false for the
         *                  address on the site itself (what other servers and an archive are given).
         * @return array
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
         * @return array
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
         * @param  array $object
         * @return array|null
         */
        function asActivityPubObject(array $object): ?array
        {
            return $object;
        }

        /**
         * This post as what is written to the member's AT Protocol account. $source is what the site
         * writes for any post: 'kind' => 'document' with 'title', 'fallback_title', 'html', 'url',
         * 'created', 'tags' and 'langs'. A content type overrides this to return it changed (another
         * kind and that kind's values), or null when the type is not written there at all.
         *
         * @param  array $source
         * @return array|null
         */
        function asAtProtoSource(array $source): ?array
        {
            return $source;
        }

        /**
         * Delete this entity
         * @todo complete this
         * @return bool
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
         * Returns the ID of this object
         * @return string
         */
        function getID()
        {
            return $this->_id;
        }

        /**
         * Retrieves an icon for this entity
         * @return mixed|string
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
         * Is called after an entity is deleted but before the delete process finishes
         * @return bool
         */
        function deleteData()
        {
            return true;
        }

        /**
         * This method is important: it'll be run by the API whenever an entity is updated.
         * It takes input from the world and saves it to the entity.
         *
         * @return true|false
         */
        function saveDataFromInput()
        {
            // Extend this
            return true;
        }

        /**
         * Set the access group of this object
         * @param mixed $access The ID of the access group or an AccessGroup object
         * return true|false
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
         * @param mixed $requested
         * @return true
         */
        function setAccessFromRequest($requested)
        {
            return $this->setAccess($this->accessFromRequest($requested));
        }

        /**
         * The access value setAccessFromRequest() stores for what a request sent.
         *
         * @param mixed $requested
         * @return string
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
         * @return string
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
         * Retrieves a version of this entity's title suitable for using in URLs
         * @return string
         */
        function getPrettyURLTitle()
        {
            $clean = preg_replace("/[^a-zA-Z0-9\/_| -]/u", '', $this->getPublicTitle());
            $clean = strtolower(trim($clean, '_'));
            $clean = preg_replace("/[\/_| -]+/u", '-', $clean);

            return urlencode($clean);
        }

        /**
         * Get the name of this entity type
         * @return string
         */
        function getEntityTypeName()
        {
            return substr(get_class($this), strrpos(get_class($this), '\\') + 1);
        }

        /**
         * Return an array of hashtags (if any) present in this entity's description.
         * @return array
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
         * Return an array of hashtags objects (if any) present in this entity's description.
         * @return array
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
         * Retrieve a text description of this entity
         * @return string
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
         * @param string $description
         */
        function setDescription($description)
        {
            $this->description = $description;
        }

        /**
         * Retrieves this object's author name
         * @return bool|string
         */
        function getAuthorName()
        {
            if ($owner = $this->getOwner()) {
                return $owner->getTitle();
            }

            return false;
        }

        /**
         * Retrieves this object's author URL
         * @return bool|string
         */
        function getAuthorURL()
        {
            if ($owner = $this->getOwner()) {
                return $owner->getURL();
            }

            return false;
        }

        /**
         * Retrieves this object's actorID URI
         * @return bool|string
         */
        function getActivityPubActorID()
        {
            if ($owner = $this->getOwner()) {
                return $owner->getActivityPubActorID();
            }

            return false;
        }

        /**
         * Retrieves the rendered HTML of this body
         * @return string
         */
        function getBody()
        {
            if (!empty($this->body)) {
                return $this->body;
            }

            return '';
        }

        /**
         * Set the body
         * @param string $body
         */
        function setBody($body)
        {
            $this->body = $body;
            $this->getBody();
        }


        /**
         * Get the URIs of all images in this entity's body HTML
         * @return array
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
         * @return bool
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
         * @return array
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
         * @param string $media_url
         * @return string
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
         * @param int $total
         * @return array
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
         * Get the time it would take to read this entity's body, in seconds.
         * @return int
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
         * Get the time it would take to read this entity's body, in minutes.
         * @return int
         */
        function getReadingTimeInMinutes()
        {
            return (int)ceil($this->getReadingTimeInSeconds() / 60);
        }

        /**
         * Sets the POSSE link for this entity to a particular service
         * @param string $service The name of the service
         * @param string $url The URL of the post
         * @param string $identifier A human-readable account identifier
         * @param string $item_id An Idno-readable item identifier
         * @param string $account_id An Idno-readable account identifier
         * @param array $other_properties (optional) additional properties to store with the link
         * @return bool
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
         * Retrieves an array of form ['service_name' => 'url'] that represents copies of this entity
         * on third-party services
         * @return array
         */
        function getPosseLinks()
        {
            if (!empty($this->posse)) {
                return $this->posse;
            }

            return array();
        }

        /**
         * Retrieve a citation that references this entity
         * @return string
         */
        function getCitation()
        {
            $host = parse_url(\Idno\Core\Idno::site()->config()->getURL(), PHP_URL_HOST);
            $shorturl = $this->getShortURL(false);

            return '(' . $host . ' s/' . $shorturl . ')';
        }

        /**
         * Retrieve a short URL that references this entity
         * @param bool $complete
         * @return null|string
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
         * @param int $id
         * @return string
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
         * Sets the short URL for this entity.
         * @return string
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
         * @param $url
         * @return bool|Entity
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
         * Retrieve a short description of this page suitable for including in page metatags
         * @param $words Number of words to limit to, if we're generating a short description on the fly (default: 25)
         * @return string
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
         * Retrieve a short description of this page suitable for including in page metatags
         * @param $words Number of words to limit to, if we're generating a short description on the fly (default: 25)
         * @return string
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
         * Return a URI endpoint to edit this object (defaults to a variation of
         * the UUID of the object)
         * @return string
         */
        function getEditURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $this->getClassSelector() . '/edit/' . $this->getID();
        }

        /**
         * Return a URI endpoint to delete this object (defaults to a variation of
         * the UUID of the object)
         * @return string
         */
        function getDeleteURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $this->getClassSelector() . '/delete/' . $this->getID();
        }

        /**
         * Retrieve the Microformats 2 root-level object type for this entity.
         * By default, this is 'h-entry'.
         *
         * @return string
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
         * @param string $user_id
         * @return true|false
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
         * @param string $user_id
         * @return true|false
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
         * @return AccessGroup | string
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
         * Is this entity public?
         * @return bool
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
         * Retrieves the access group for ActivityPub To
         * @return array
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
         * Is this entity a reply to another entity?
         * @return bool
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
         * @return array|bool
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
         * @return type
         */
        function getCollection()
        {
            return $this->collection;
        }

        /**
         * Populate the attributes of this object from an array
         *
         * @param array $array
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
         * an array
         *
         * @return array
         */

        function saveToArray()
        {
            $array = $this->attributes;
            $array['entity_subtype'] = get_class($this);

            return $array;
        }

        /**
         * Generate a base metadata array for use in feeds.
         *
         * @return array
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
         * @param $feed_view If set to true, draws a version of the entity suitable for including in a feed, eg
         *                   RSS (false by default)
         * @param $prefix If set, adds a suffix to the template name. eg entity/Entry becomes entity/Entry/suffix.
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
         * (note that the namespace is stripped) and the current default template.
         *
         * @return string The rendered entity.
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
         * Serialize this entity
         * @return array|mixed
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
         * @return string
         */
        static function getPermalinkRoute()
        {
            // Any one path segment: the path may arrive percent-encoded or decoded
            // (see getBySlug()). No dot, so that file names are never slugs.
            return '/[0-9]{4}/([^/.]+)';
        }

        /**
         * Return a website address to view this object (defaults to the UUID
         * of the object)
         *
         * @param $new If set to true, doesn't attempt to generate a URL from a presaved uuid
         * @return string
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
         * @return string
         */
        function getObjectURL()
        {
            return $this->getURL();
        }

        /**
         * Wrapper for getURL
         * @return string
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
         * Wrapper for getURL, specifically for syndication
         * @return string
         */
        function getSyndicationURL()
        {
            return $this->getDisplayURL();
        }

        /**
         * Many properties in mf2 can have either a simple string value or a complex
         * object value, "u-in-reply-to h-cite" is a common example. This function
         * takes a possibly mixed array, and returns an array of only strings.
         * @param $arr An array of URL strings
         * @param bool $filter_urls If true (default), will remove URL parameters and anchors
         * @return array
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
         * Add webmentions as annotations based on Microformats 2 data
         *
         * @param string $source The source URL
         * @param string $target The target URL (i.e., the page on this site that was pinged)
         * @param array $source_response The Webservice response from fetching the source page
         * @param array $source_mf2 Parsed Microformats 2 content from $source
         * @return bool Success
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
                                Webmention::sendWebmentionPayload($this->getDisplayURL(), $reply_url);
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
         * @param array $annotations
         * @return array<string, list<string>>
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
         * @param array  $annotations
         * @param string $permalink
         * @return int|null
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
         * @param mixed $url
         * @return string
         */
        private static function cleanAnnotationAddress($url)
        {
            return \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var(is_string($url) ? $url : '', FILTER_SANITIZE_URL)));
        }

        /**
         * Is an annotation that another page sent as a webmention known by this address?
         *
         * @param string $permalink
         * @param string $source The page that is sending now
         * @return bool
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
         * @param string $key
         * @param string|null $subtype The kind the annotation is of (`like`, `reply`, ...): only that kind is looked in
         * @return bool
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
         * Removes the annotation with the URL $annotation_url from this entity
         * @param string $annotation_url Annotation URL to remove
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
         * Recursive helper function for parsing webmentions.
         *
         * @param array $item h-entry to interpret
         * @param array $author h-card for the author of $item
         * @param array $mentions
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
         * Adds an annotation to the entity.
         * @param string $subtype Annotation subtype. 'comment' etc.
         * @param string $owner_name Name of the annotation's owner
         * @param string $owner_url Annotation owner's URL
         * @param string $owner_image Annotation owner's image, if one exists (include a blank string otherwise)
         * @param string $content Content of the annotation
         * @param string|null $annotation_url If included, the existing URL of this annotation
         * @param int $time The UNIX timestamp associated with this annotation (if set to 0, as is default, will be current time)
         * @param string $title The title associated with this annotation (blank by default)
         * @param array $extra_fields Any extra fields and values that should be stored on the annotation object
         * @param bool $send_notification Should this call trigger a notifiation? (Default: yes)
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
         * @param string $address
         * @return \Idno\Entities\User|null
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
         * @return string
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
         * @param mixed $key
         * @return string|null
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
         * @param mixed $address
         * @return string|null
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
         * @param array  $annotation
         * @param string $key
         * @return bool
         */
        private static function isMadeHere($annotation, $key)
        {
            // (a comment made here before the mark existed is told by its permalink being its key: upgraded comments rely on this)
            return array_key_exists('made_here', $annotation) ? !empty($annotation['made_here']) : (($annotation['permalink'] ?? null) === (string) $key);
        }

        /**
         * Has the specified user annotated this entity?
         * @param $subtype
         * @param bool $owner_url
         * @return bool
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
         * Determines whether the current user can edit the specified annotation
         * @param array|string $annotation
         * @return bool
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
         * @return bool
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
         * @return string|null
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
         * @param array                $annotation
         * @param \Idno\Entities\User $user
         * @return bool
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
         * Retrieve an annotation type via its id
         * @param type $uuid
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
         * Retrieve an annotation via its id
         * @param type $uuid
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
         * @param string $subtype The type of annotation. eg, 'comment'
         * @return array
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
         * @param string $address
         * @return string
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
         * @param array $annotations
         * @return array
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
         * @param array $annotation
         * @return array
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
         * Retrieves all annotations associated with this object
         * @return array
         */
        function getAllAnnotations()
        {
            if (!empty($this->annotations) && is_array($this->annotations)) {
                return array_map(fn ($list) => is_array($list) ? $this->withoutHiddenMembersAnnotations($list) : $list, $this->annotations);
            }

            return array();
        }

        /**
         * Count the number of annotations of a particular subtype this entity has
         *
         * @param string $subtype Annotation type (eg 'comments')
         * @return int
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
         * @return array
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
         * @param string $id
         * @return bool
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
         * Rationalize annotations by updating author details for annotations when authors are local users
         */
        function setLocalAuthorsForAnnotations()
        {
            $this->annotations = self::rationalizeAnnotations($this->annotations);
        }

        /**
         * Rationalize an annotations array by updating author details for annotations when authors are local users
         * @param $annotations_array
         * @return mixed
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
         * icons, etc are up to date
         * @param $annotations_sub_array
         * @return mixed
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
         * Retrieves a list of UUIDs of annotation owners
         * @param bool $local If set to true, only returns UUIDs of users who belong to this Idno site
         * @return array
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
         * Allows you to query for a property value as you would an array
         * @param mixed $offset
         * @return bool
         */
        function offsetExists(mixed $offset): bool
        {
            return empty($this->attributes[$offset]);
        }

        /**
         * Allows you to retrieve a property value as you would an array
         * @param mixed $offset
         * @return mixed
         */
        function offsetGet(mixed $offset): mixed
        {
            return $this->attributes[$offset];
        }

        /**
         * Allows you to set a property value as you would an array
         * @param mixed $offset
         * @param mixed $value
         */
        function offsetSet(mixed $offset, mixed $value): void
        {
            $this->attributes[$offset] = $value;
        }

        /**
         * Allows you to unset a property value as you would an array
         * @param mixed $offset
         */
        function offsetUnset(mixed $offset): void
        {
            unset($this->attributes[$offset]);
        }

        /**
         * Retrieve this object's stored attributes
         * @return array
         */
        function getAttributes()
        {
            return $this->attributes;
        }

    }

}
