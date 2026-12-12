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

        /**
         * The classes that already have an `object/getbyurl` listener, by event dispatcher.
         * Keyed by the dispatcher so that a replaced dispatcher gets its own listeners and a
         * discarded one is not kept alive by this list.
         *
         * @var \WeakMap|null
         */
        private static $getByUrlListeners = null;

        public function registerEventHooks()
        {
            $dispatcher = \Idno\Core\Idno::site()->events();
            if (empty($dispatcher)) {
                return;
            }

            // Every entity that is built calls this, so a listener bound to the entity would
            // keep each of them alive for the life of the process, and would run once for each.
            // One static listener for each class does the same lookups in the same order (the
            // order in which the classes were first built) and holds no entity.
            $class = static::class;
            self::$getByUrlListeners ??= new \WeakMap();
            $registered = self::$getByUrlListeners[$dispatcher] ?? [];
            if (isset($registered[$class])) {
                return;
            }
            $registered[$class] = true;
            self::$getByUrlListeners[$dispatcher] = $registered;

            // Attempt to find content by URL
            $dispatcher->addListener('object/getbyurl', static function (\Idno\Core\Event $event) use ($class) {

                $url = $event->data()['url'];
                $object = $event->response();

                if (!empty($url) && empty($object)) {

                    if ($result = $class::getOneFromAll(array('url' => $url))) {
                        $event->setResponse($result);
                        return;
                    }

                    if ($result = $class::getOneFromAll(array('canonical' => $url))) {
                        $event->setResponse($result);
                        return;
                    }

                    $bits = explode('/', $url);
                    $slug = end($bits);

                    if ($result = $class::getBySlug($slug)) {
                        $event->setResponse($result);
                    }
                }
            });
        }

        /**
         * Set the owner of this entity to a particular user
         *
         * @param User $owner
         * @return true|false
         */

        function setOwner($owner)
        {
            if ($owner instanceof \Idno\Entities\User) {
                $this->owner = $owner->getUUID();

                return true;
            } else {
                $this->owner = $owner;
            }

            return false;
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
            if (!empty($this->uuid)) {
                return $this->uuid;
            }
            //                if ($url = $this->getURL(true)) { // Using URLs here is a bad plan. UUIDs must always be unique, even across time...
            //                    return $url;
            //                }
            if (!empty($this->_id)) {
                return \Idno\Core\Idno::site()->config()->url . 'view/' . $this->_id;
            }

            return false;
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

            if (empty($object)) {
                $object = static::getByUUID($identifier);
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
         * Is this a value one thing can be looked up by: a text, and not an empty one?
         *
         * The finders that take an id, an address, a handle or an email address ask this before
         * they ask the database anything. A value that comes from a request can be an array
         * (name[]=x, name[$gt]=x, an object in a JSON body), which the database would read as a
         * condition of the sender's choosing and not as a value; for anything that is no text
         * the answer is that there is no such thing.
         *
         * @param  mixed $value
         * @return bool
         */
        static function isLookupValue($value)
        {
            return is_string($value) && $value !== '';
        }

        /**
         * Retrieve a single record by its database ID
         * @param string $id A text, or an object with a text form (the id object of a database driver)
         * @return Entity|false
         */

        static function getByID($id)
        {
            if (is_object($id) && method_exists($id, '__toString')) {
                $id = (string) $id;
            }
            if (!static::isLookupValue($id)) {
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
         * Retrieve a single record by its UUID
         * @param string $uuid
         * @param bool $cached Retrieve a cached version if one exists.
         * @return bool|Entity
         */

        static function getByUUID($uuid, $cached = true)
        {
            if (!static::isLookupValue($uuid)) {
                return false;
            }
            if (!empty(self::$entity_cache[$uuid]) && $cached) return self::$entity_cache[$uuid];
            $return = static::getOneFromAll(array('uuid' => $uuid));
            if ($return instanceof Entity) self::$entity_cache[$uuid] = $return;
            return $return;
        }

        /**
         * Attempt to retrieve an entity by it's url (not the same as UUID).
         * This function will try and get an entity by a URL, calling out to an event (object/getbyurl) to allow for extension.
         * Important, this is not always going to be 100%, since urls are not guaranteed unique for all time in the database, although they almost
         * always are, they don't have the same guarantees as UUIDs or IDs.
         * @param type $url
         * @return \Idno\Common\Entity|false
         */
        static function getByURL($url, $cached = true)
        {
            if (!static::isLookupValue($url)) {
                return false;
            }
            if (isset(self::$entity_cache[$url]) && $cached) return self::$entity_cache[$url];

            if (!self::isLocalUUID($url)) {
                return false;
            }

            $return = \Idno\Core\Idno::site()->events()->triggerEvent('object/getbyurl', [
                'url' => $url
            ], false);

            if (!empty($return)) {
                self::$entity_cache[$url] = $return;
            }

            return $return;
        }

        /**
         * Invalidate the cache for a particular entity
         * @param $uuid
         */
        static function invalidateCache($uuid)
        {
            if (isset(self::$entity_cache[$uuid])) unset(self::$entity_cache[$uuid]);
        }

        /**
         * Determines whether the given UUID refers to a local object (in which case it returns true)
         * or a remote object (in which case it turns false)
         * @param $uuid
         * @return bool
         */
        static function isLocalUUID($uuid)
        {
            // If $uuid is not valid, return false
            if (empty($uuid) || !is_string($uuid)) {
                return false;
            }

            // Parse the UUID
            if (($uuid_parse = parse_url($uuid)) && ($url_parse = parse_url(\Idno\Core\Idno::site()->config()->url))) {
                if (!empty($uuid_parse['host'])) {
                    if ($uuid_parse['host'] == $url_parse['host']) {
                        return true;
                    }
                }
            }

            return false;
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
         * and whatever is sent to other servers, which is put together while the owner is
         * signed in. The same as getTitle() unless an entity's title depends on who reads it.
         *
         * @return string
         */
        function getPublicTitle()
        {
            return $this->getTitle();
        }

        /**
         * Where this entity is, as far as a viewer may be told. An entity that keeps its
         * location from some viewers (a check-in, for a while) overrides this method, and only
         * this one: every form of an entity that gives a position, a place name or an address
         * (templates, feeds, JSON, KML, ActivityPub) reads them here and never from the stored
         * fields.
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
            $viewer = $session ? $session->currentUser() : null;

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
         * Does this entity tell other sites about itself by webmention? Only a post that is public and
         * published does: a draft, or a post only some people may see, was never announced, so deleting
         * it announces nothing either (an empty publish status counts as published).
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

        /// Publish status of a post hidden because its author was banned with all their posts
        const MODERATION_HIDDEN = 'hidden';

        /**
         * Have the moderators taken this entity down? It is then hidden like any unpublished
         * entity (see isHiddenByPublishStatus()), its author can no longer edit or delete it
         * (see canEdit()), and saving it cannot change its publish status.
         *
         * @return bool
         */
        public function isModerated()
        {
            return in_array($this->moderation_status, [self::MODERATION_REMOVED, self::MODERATION_HIDDEN], true);
        }

        /**
         * Why this entity is taken down: MODERATION_REMOVED, MODERATION_HIDDEN, or an empty
         * string when it is not.
         *
         * @return string
         */
        public function getModerationStatus()
        {
            return $this->isModerated() ? $this->moderation_status : '';
        }

        /**
         * Take this entity down. The publish status it had is kept for unmoderate(). The
         * caller saves the entity (with $overrideAccess, or as an administrator).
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
                $this->moderation_prior_status = empty($prior) ? 'published' : $prior;
            }
            $this->moderation_status = $status;
            $this->publish_status = $status;
        }

        /**
         * Undo moderate(): the entity gets the publish status it had. The caller saves it.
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
            $current_user_id = $session ? $session->currentUserUUID() : false;
            if (empty($user_id)) {
                $user_id = $current_user_id;
            }
            if (empty($user_id)) return true;

            if ($this->getOwnerID() == $user_id) return false;

            if ($user_id == $current_user_id) {
                return !$session->isAdmin();
            }
            if (($user = User::getByUUID($user_id)) && $user->isAdmin()) {
                return false;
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
                $user_id = \Idno\Core\Idno::site()->session()->currentUserUUID();
            }
            $access = $this->getAccess();

            if ($access == 'PUBLIC') return true;
            if ($access == 'SITE' && \Idno\Core\Idno::site()->session()->isLoggedIn()) return true;
            if ($this->getOwnerID() == $user_id) return true;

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

            // An entity the moderators have taken down stays hidden whatever a form set
            if ($this->isModerated()) {
                $this->publish_status = $this->moderation_status;
            }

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
            if (empty($this->created)) {
                $this->created = time();
            }
            $this->updated = time();

            // Set published status if not already set
            if (empty($this->publish_status)) {
                $this->setPublishStatus('published');
            }

            // Save it to the database

            if (\Idno\Core\Idno::site()->events()->triggerEvent('save', array('object' => $this))) { // dispatch('save', $event)->response()) {
                $result = \Idno\Core\Idno::site()->db()->saveObject($this);
            } else {
                $result = false;
            }
            if (!empty($result)) {
                if (empty($this->_id)) {
                    $this->_id = $result;
                    $this->uuid = $this->getUUID();
                    \Idno\Core\Idno::site()->db()->saveObject($this);
                    $this->linkAttachedFiles();
                    \Idno\Core\Idno::site()->events()->triggerEvent('saved', ['object' => $this]);
                } else {
                    $this->linkAttachedFiles();
                    // `annotations_only`: the save changed nothing but the annotations (see saveAnnotations()); the listeners that tell
                    // other servers about the post's content have nothing to tell
                    \Idno\Core\Idno::site()->events()->triggerEvent('updated', ['object' => $this, 'annotations_only' => $this->annotationsOnlySave]);
                }

                self::invalidateCache($this->uuid);
                return $this->_id;
            } else {
                return false;
            }
        }

        /**
         * Saves a change that only added, updated or removed annotations (a like, a reply, a webmention): the `updated` event it fires says so
         * (`annotations_only`), and the listeners that tell other servers about the post's content (federation, the sync to a PDS) do nothing
         * for it. The flag lasts for this one save.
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
            // What the removal of an account deletes is not taken back one post at a time
            if (\Idno\Core\AccountContent::removalInProgress()) {
                return;
            }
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
                if ($entity->getUUID() != $this->getUUID()) {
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
            $attachments[] = [
                '_id' => $file['_id'],
                'url' => \Idno\Core\Idno::site()->config()->url . 'file/' . $file['_id'] . '/' . urlencode($file['filename']),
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
         * Record this entity's UUID on each of its stored files, so that the
         * file endpoint can enforce this entity's access permissions.
         * Called from save(), once the entity has a UUID.
         *
         * @return void
         */
        public function linkAttachedFiles()
        {
            $uuid = $this->getUUID();
            if (empty($uuid)) {
                return;
            }
            $ids = $this->getAttachedFileIDs();
            if (empty($ids)) {
                return;
            }
            $fs = \Idno\Core\Idno::site()->filesystem();
            if (empty($fs)) {
                return;
            }
            foreach ($ids as $id) {
                try {
                    $fs->updateMetadata($id, ['attached_entity' => $uuid]);
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->warning('Could not link file ' . $id . ' to its entity: ' . $e->getMessage());
                }
            }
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
         * Delete a single attachment by its id
         * @param type $id
         */
        function deleteAttachment($id)
        {
            if ($attachments = $this->getAttachments()) {
                foreach ($attachments as $key => $attachment) {
                    if ($id == (string)$attachment['_id']) {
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
         * @return array
         */
        function getAttachments()
        {
            if (!empty($this->attachments)) {
                if (!empty(\Idno\Core\Idno::site()->config()->attachment_base_host)) {
                    $attachments = $this->attachments;
                    foreach ($this->attachments as $key => $value) {
                        if (!empty($value['url'])) {
                            $host = parse_url($value['url'], PHP_URL_HOST);
                            $value['url'] = str_replace($host, \Idno\Core\Idno::site()->config()->attachment_base_host, $value['url']);
                            if (empty($value['filename'])) {
                                $value['filename'] = basename($value['url']);
                            }
                            if (empty($value['mime_type'])) {
                                $value['mime_type'] = 'application/octet-stream';
                            }
                            $attachments[$key] = $value;
                        }
                    }
                    $this->attachments = $attachments;
                }

                return $this->attachments;
            } else {
                return array();
            }
        }

        /**
         * Returns an array of activitypub formatted attachments for this entity.
         * @return array
         */
        function getFormattedAttachments()
        {
            $images = [];
            if ( 'image' === $this?->getActivityStreamsObjectType() &&
             !empty($this->attachments)) {
                foreach ($this->attachments as $attachment) {
                    if (!empty($attachment['url'])) {
                        $image = (object)[
                            'type' => ucfirst(explode('/', $attachment['mime-type'])[0]),
                            'mediaType' => $attachment['mime-type'],
                            'url' => $attachment['url'],
                            'name' => $this->getShortDescription()
                        ];
                        $images[] = $image;
                    }
                }
            } else {
                $images = $this->getFormattedImagesFromBody();
            }
            return $images;
        }

        /**
         * Delete this entity
         * @todo complete this
         * @return bool
         */
        function delete()
        {
            // What the moderators have taken down is evidence: only an administrator (or
            // code that has set the database to ignore access) deletes it, whichever page
            // or protocol the request came through.
            if ($this->isModerated()) {
                $session = \Idno\Core\Idno::site()->session();
                $administrator = $session && $session->isAdmin() && $this->getOwnerID() != $session->currentUserUUID();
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

                    $attachments = $this->getAttachments();
                    if (!empty($attachments)) {
                        $this->deleteAttachments();
                    }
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
            $this->access = $access;

            return true;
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
                $doc = new \DOMDocument();
                $doc->loadHTML($body);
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
                $doc = new \DOMDocument();
                $doc->loadHTML($body);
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
         * Sets the short URL for this entity.
         * @return string
         */
        function setShortURL()
        {
            function shorten($id, $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ')
            {
                $base = strlen($alphabet);
                $short = '';
                while ($id) {
                    $id = ($id - ($r = $id % $base)) / $base;
                    $short = $alphabet[$r] . $short;
                };

                return $short;
            }

            $seed = mt_rand(); //rand(0, 99999999);
            $code = shorten($seed);
            while ($entity = static::getByShortURL($code)) {
                $code = shorten(mt_rand()); //shorten(rand(0, 99999999));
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
            if (!static::isLookupValue($url)) {
                return false;
            }
            $url = str_replace(\Idno\Core\Idno::site()->config()->url . 's/', '', $url);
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

            if (!empty($user_id) || !\Idno\Core\Idno::site()->session()->isLoggedOn()) return false;
            if (!\Idno\Core\Idno::site()->canWrite($user_id)) return false;

            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserUUID();
            }

            if ($user_id = \Idno\Core\Idno::site()->session()->currentUserUUID()) {
                $user = \Idno\Core\Idno::site()->session()->currentUser();
            } else {
                $user = User::getByUUID($user_id);
            }

            // What the moderators have taken down can only be changed by administrators,
            // and not by its author even if they are one
            if ($this->isModerated() && (!$user->isAdmin() || $this->getOwnerID() == $user_id)) return false;

            if ($user->isAdmin()) {
                return true;
            }

            if ($this->getOwnerID() == $user_id) return true;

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
                $user_id = \Idno\Core\Idno::site()->session()->currentUserUUID();
            }

            // Unpublished entities are for their owner and admins only, whatever their access setting
            if ($this->isHiddenByPublishStatus($user_id)) return false;

            // What a closed account owns (it is being deleted) is for administrators only,
            // unless it is the site's (a static page an administrator wrote)
            if ($this->isHiddenByClosedOwner($user_id)) return false;

            $access = $this->getAccess();

            if ($access == 'PUBLIC') return true;
            if ($access == 'SITE' && \Idno\Core\Idno::site()->session()->isLoggedIn()) return true;
            if ($this->getOwnerID() == $user_id) return true;

            if ($user = User::getByUUID($user_id)) {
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
         * Is this entity hidden from a viewer because the account that owns it is closed (it
         * is being deleted: see User::close())? Administrators are shown it; what belongs to
         * the site (\Idno\Core\AccountContent) is never hidden. Listings and counts leave
         * the same entities out (DataConcierge::closedAccountsExclusion()).
         *
         * @param  string $user_id The viewer; the member who is signed in when empty
         * @return bool
         */
        function isHiddenByClosedOwner($user_id = '')
        {
            $owner = $this->getOwnerID();
            if (empty($owner) || !User::uuidIsClosed($owner) || \Idno\Core\AccountContent::keeps(get_class($this))) {
                return false;
            }
            if (empty($user_id)) {
                $user_id = \Idno\Core\Idno::site()->session()->currentUserUUID();
            }
            $viewer = $user_id ? User::getByUUID($user_id) : false;

            return !($viewer instanceof User && $viewer->isAdmin());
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
                'uuid' => $this->getUUID(),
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
                $object['annotations'] = $this->annotations;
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
            $rssItem->appendChild($page->createElement('guid', $item->getUUID()));
            $rssItem->appendChild($page->createElement('pubDate', date(DATE_RSS, $item->created)));

            // Needed for WP import into Idno
            $rssItem->appendChild($page->createElement('wp:post_type', 'post'));
            $rssItem->appendChild($page->createElement('wp:status', 'publish'));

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
            if (!empty($location['latitude']) && !empty($location['longitude'])) {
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
                        foreach ($annotations as $annotation) {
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
         * Get the routing regular expression for entities based
         * on the configured permalink structure. By convention
         * the route must contain one matching group that matches
         * either the post ID or the post slug.
         * @return string
         */
        static function getPermalinkRoute()
        {
            $parts = explode('/', \Idno\Core\Idno::site()->config()->getPermalinkStructure());
            $result = implode('/', array_map(function ($part) {
                switch ($part) {
                    case ':id':
                        return '([A-Za-z0-9]+)';
                    case ':slug':
                        // Any one path segment: the path may arrive percent-encoded or decoded
                        // (see getBySlug()). No dot, so that file names are never slugs.
                        return '([^/.]+)';
                    case ':year':
                        return '[0-9]{4}';
                    case ':month':
                        return '[0-9]{2}';
                    case ':day':
                        return '[0-9]{2}';
                    default:
                        return $part;
                }
            }, $parts));

            return $result;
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

            // build the permalink based on the configured structure
            $parts = explode('/', \Idno\Core\Idno::site()->config()->getPermalinkStructure());

            if (
                (!in_array(':slug', $parts) || $this->getSlug()) &&
                (!in_array(':id', $parts) || $this->getID())
            ) {
                $path = implode('/', array_map(function ($part) {
                    switch ($part) {
                        case ':id':
                            return $this->getID();
                        case ':slug':
                            return $this->getSlug();
                        case ':year':
                            return date('Y', $this->created);
                        case ':month':
                            return date('m', $this->created);
                        case ':day':
                            return date('d', $this->created);
                        default:
                            return $part;
                    }
                }, $parts));

                return \Idno\Core\Idno::site()->config()->getDisplayURL() . ltrim($path, '/');
            }

            $new = false;
            if ($args = func_get_args()) {
                if ($args[0] === true) {
                    $new = true;
                }
            }

            $id = $this->getID();
            if (!$new && !empty($id)) {
                $uuid = $this->getUUID();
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
                // A source that has gone withdraws its mention; one that was never stored changes nothing, and nothing is saved for it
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
                    // A member of another site cannot be shown as a member of this one
                    // (addresses are judged as they will be stored)
                    $clean = function ($url) {
                        return \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var(is_string($url) ? $url : '', FILTER_SANITIZE_URL)));
                    };
                    $mentions['owner']['url'] = $clean($mentions['owner']['url']);
                    if (!self::isAddressOnThisSite($source) && self::isAddressOnThisSite($mentions['owner']['url'])) {
                        $mentions['owner']['url'] = $clean($source);
                    }

                    $kept = [];
                    $before = is_array($this->annotations) ? $this->annotations : [];
                    foreach ($mentions['mentions'] as $mention) {
                        // The annotation is known by the address the page gives for itself,
                        // which is what a reader should be linked to...
                        $permalink = !empty($mention['url']) ? (string) $mention['url'][0] : $source;

                        // Special exemption for bridgy
                        if ((strpos($source, 'https://brid-gy.appspot.com/') !== false) && in_array($mention['type'], array('like', 'share', 'rsvp')) && !empty($mention['url'])) {
                            $permalink = \Idno\Core\Idno::site()->template()->getURLWithVar('known_from', $source, implode('', $mention['url']));
                        }
                        // ... unless that is no address that can be kept, an address on this
                        // site (those belong to what was made here) or the address of another
                        // page's annotation. Then it is known by the page that sent the
                        // webmention, which the endpoint has fetched.
                        $permalink = $clean($permalink);
                        if ($permalink === ''
                            || self::isAddressOnThisSite($permalink)
                            || $this->isAnnotationAddressOfAnotherSource($permalink, $source)
                        ) {
                            $permalink = $clean($source);
                        }

                        // A source that gives no date is dated by the first time it was stored: sending it again is not a change
                        $created = $mention['created'] ?? null;
                        if (empty($created)) {
                            $created = $this->storedWebmentionTime($before, $permalink);
                        }
                        $fields = (array) $mention['fields'];
                        $fields['webmention_source'] = $source;
                        if (!$this->addAnnotation($mention['type'], $mentions['owner']['name'], $mentions['owner']['url'], $mentions['owner']['photo'], $mention['content'], $permalink, $created, $mention['title'], $fields, true, false)) {
                            $return = false;
                        } else {
                            $kept[] = $mention['type'] . ' ' . $permalink;
                        }
                    }
                    // What this page sent before and does not say any more
                    $this->removeWebmentionAnnotations($source, $kept);
                    $after = is_array($this->annotations) ? $this->annotations : [];
                    if (self::annotationValues($before) === self::annotationValues($after)) {
                        // What the source says is what is stored: nothing is saved or sent on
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
         * Is this an address on this site? Decided by the host name alone, whatever the
         * scheme, the port and the path, against the address the site is configured with.
         *
         * @param  string $url
         * @return bool
         */
        static function isAddressOnThisSite($url)
        {
            $host = self::hostOfAddress($url);
            if ($host === '') {
                return false;
            }
            $config = \Idno\Core\Idno::site()->config();
            $own = [self::hostOfAddress((string) $config->getURL()), self::hostOfAddress((string) $config->getDisplayURL())];
            if (!empty($config->host) && is_string($config->host)) {
                $own[] = self::hostOfAddress('http://' . $config->host . '/');
            }

            return in_array($host, array_filter($own), true);
        }

        /**
         * The host name of an http or https address, in lower case; empty for anything else
         */
        private static function hostOfAddress($url)
        {
            $parts = is_string($url) ? parse_url(trim($url)) : false;
            if (empty($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
                return '';
            }

            return rtrim(strtolower($parts['host']), '.');
        }

        /**
         * Was this annotation made on this site (a member's comment or like, an imported
         * comment), rather than received as a webmention? One made here is known by an
         * annotation address of this site (<post>/annotations/<id>, the address it is also
         * stored under), which a webmention is never given, and has no webmention_source.
         * A webmention never changes or removes such an annotation.
         *
         * @param  string $local_url  The address the annotation is stored under
         * @param  array  $annotation The stored annotation
         * @return bool
         */
        static function isLocalAnnotation($local_url, $annotation)
        {
            if (!is_array($annotation) || !empty($annotation['webmention_source'])) {
                return false;
            }
            $permalink = (string) ($annotation['permalink'] ?? '');

            return $permalink === '' || $permalink === (string) $local_url || self::isLocalAnnotationAddress($permalink);
        }

        /**
         * Is this the address of an annotation on this site, <post>/annotations/<id>?
         *
         * @param  string $url
         * @return bool
         */
        static function isLocalAnnotationAddress($url)
        {
            return self::isAddressOnThisSite($url)
                && preg_match('#/annotations/[^/]*/?$#', (string) parse_url((string) $url, PHP_URL_PATH)) === 1;
        }

        /**
         * Does this stored annotation belong to the page at $source, so that a webmention
         * from that page may change or remove it? Never one made on this site. One stored
         * with the page that sent it (webmention_source) belongs to that page only; one
         * stored before that was recorded belongs to the page it is known by.
         *
         * @param  string $local_url  The address the annotation is stored under
         * @param  array  $annotation The stored annotation
         * @param  string $source     The page that sent the webmention
         * @return bool
         */
        static function isAnnotationFromSource($local_url, $annotation, $source)
        {
            if (!is_array($annotation) || (string) $source === '' || self::isLocalAnnotation($local_url, $annotation)) {
                return false;
            }
            if (!empty($annotation['webmention_source'])) {
                return $annotation['webmention_source'] === $source;
            }

            return (string) ($annotation['permalink'] ?? '') === (string) $source;
        }

        /**
         * Is an annotation that another page sent already known by this address?
         */
        private function isAnnotationAddressOfAnotherSource($permalink, $source)
        {
            foreach ($this->getAllAnnotations() as $annotations) {
                foreach ((array) $annotations as $annotation) {
                    if (is_array($annotation) && ($annotation['permalink'] ?? '') === $permalink
                        && !empty($annotation['webmention_source']) && $annotation['webmention_source'] !== $source
                    ) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Remove the annotations that the page at $source sent as webmentions, and nothing
         * else: never an annotation made on this site, and never another page's. The caller
         * saves the entity.
         *
         * @param  string   $source The page that sent the webmention
         * @param  string[] $keep   Annotations to leave, each as "<subtype> <address it is known by>"
         * @return int How many were removed
         */
        function removeWebmentionAnnotations($source, array $keep = [])
        {
            $annotations = $this->annotations;
            if (empty($annotations) || !is_array($annotations)) {
                return 0;
            }
            $removed = 0;
            foreach ($annotations as $subtype => $array) {
                if (!is_array($array)) {
                    continue;
                }
                foreach ($array as $local_url => $annotation) {
                    if (self::isAnnotationFromSource($local_url, $annotation, $source)
                        && !in_array($subtype . ' ' . ($annotation['permalink'] ?? ''), $keep, true)
                    ) {
                        unset($annotations[$subtype][$local_url]);
                        $removed++;
                    }
                }
            }
            if ($removed) {
                $this->annotations = $annotations;
            }

            return $removed;
        }

        /**
         * The id of the page anchor of an annotation on its post's page. A comment's link is
         * that anchor: <post address>#annotation-<id>.
         *
         * @param  string $local_url The annotation's local address (the key it is stored under)
         * @return string
         */
        static function annotationAnchor($local_url)
        {
            return 'annotation-' . preg_replace('/[^A-Za-z0-9_-]/', '', basename((string) parse_url((string) $local_url, PHP_URL_PATH)));
        }

        /**
         * Put back an annotation that was taken out with removeAnnotation(), under the local
         * address it had and with the data it had. Nothing is announced: no event is
         * triggered and nobody is notified. The caller saves the entity.
         *
         * @param  string $subtype    The type of annotation, eg 'reply'
         * @param  string $local_url  The local address the annotation was stored under
         * @param  array  $annotation The annotation as getAnnotation() returned it
         * @return bool False if the address is not one of this entity's, or is in use
         */
        function restoreAnnotation($subtype, $local_url, array $annotation)
        {
            $subtype = (string) $subtype;
            $local_url = (string) $local_url;
            // The address must be an annotation address. (It is not compared with this
            // entity's own address: a site can be known by more than one host name.)
            if ($subtype === '' || !preg_match('#^https?://[^\s"<>]+/annotations/[A-Za-z0-9]+$#', $local_url)) {
                return false;
            }
            if ($this->getAnnotation($local_url)) {
                return false;
            }
            $annotations = $this->annotations;
            if (empty($annotations) || !is_array($annotations)) {
                $annotations = [];
            }
            if (empty($annotations[$subtype]) || !is_array($annotations[$subtype])) {
                $annotations[$subtype] = [];
            }
            $annotations[$subtype][$local_url] = $annotation;
            $this->annotations = $annotations;

            return true;
        }

        /**
         * The annotations as values that can be compared whatever their keys: for each type, the sorted encodings of its annotations.
         *
         * @param array $annotations
         * @return array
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
                    if (is_array($annotation) && ($annotation['permalink'] ?? null) === $permalink && !self::isLocalAnnotation($key, $annotation)) {
                        return (int) ($annotation['time'] ?? 0) ?: null;
                    }
                }
            }

            return null;
        }

        /**
         * Removes the annotation with the URL $annotation_url from this entity
         * @param string $annotation_url Annotation URL to remove
         */
        function removeAnnotation($annotation_url)
        {
            if (!empty($this->annotations)) {
                $annotations = $this->annotations;
                if (is_array($annotations)) {
                    foreach ($annotations as $subtype => $array) {
                        if (is_array($array)) {
                            // try to remove the annotation by its local /annotation url
                            if (array_key_exists($annotation_url, $array)) {
                                unset($annotations[$subtype][$annotation_url]);
                                $this->annotations = $annotations;

                                return true;
                            }
                            // try to remove the annotation by its source permalink
                            foreach ($array as $local_url => $properties) {
                                if (isset($properties['permalink']) && $properties['permalink'] === $annotation_url) {
                                    unset($annotations[$subtype][$local_url]);
                                    $this->annotations = $annotations;

                                    return true;
                                }
                            }
                        }
                    }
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
         * @param bool $persist Save the entity now (Default: yes). A caller that sets several annotations passes false, saves once with saveAnnotations() and announces what it changed
         * @return bool Depending on success
         */
        function addAnnotation($subtype, $owner_name, $owner_url, $owner_image, $content, $annotation_url = null, $time = null, $title = '', $extra_fields = [], $send_notification = true, $persist = true)
        {
            // These are printed as the addresses of links and images, and may come from
            // another site: keep them only if they are http or https addresses.
            $owner_url = \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var($owner_url, FILTER_SANITIZE_URL)));
            $owner_image = \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var($owner_image, FILTER_SANITIZE_URL)));
            $annotation_url = \Idno\Core\UrlValidator::httpUrl(strip_tags((string) filter_var($annotation_url, FILTER_SANITIZE_URL)));
            $owner_name = strip_tags($owner_name);
            $title = strip_tags($title);

            if (empty($subtype)) return false;

            // The page that sent this annotation as a webmention, if one did
            $source = '';
            if (is_array($extra_fields) && isset($extra_fields['webmention_source'])) {
                $source = is_string($extra_fields['webmention_source']) ? \Idno\Core\UrlValidator::httpUrl($extra_fields['webmention_source']) : '';
                if ($source === '') {
                    unset($extra_fields['webmention_source']);
                } else {
                    $extra_fields['webmention_source'] = $source;
                }
            }
            // Annotation addresses of this site are given out here, to annotations made here
            if (!empty($annotation_url) && self::isLocalAnnotationAddress($annotation_url)) {
                return false;
            }
            $given_url = !empty($annotation_url);
            if (empty($annotation_url)) {
                // Made here: it is known by the address it is stored under
                $local_url = $this->newAnnotationAddress();
                $annotation_url = $local_url;
            }
            $post_existed = false;
            // An annotation that came from elsewhere replaces the one it replaced before:
            // the one the same page sent, or, for one stored before the page was recorded,
            // the one known by the same address. Never one that was made on this site.
            if ($given_url && !empty($this->annotations[$subtype]) && is_array($this->annotations[$subtype])) {
                foreach ($this->annotations[$subtype] as $existing_local_url => $existing_annotation) {
                    if (!is_array($existing_annotation) || self::isLocalAnnotation($existing_local_url, $existing_annotation)) {
                        continue;
                    }
                    if (!empty($existing_annotation['webmention_source'])) {
                        $same = ($source !== '' && $existing_annotation['webmention_source'] === $source);
                    } else {
                        $existing_permalink = (string) ($existing_annotation['permalink'] ?? '');
                        $same = ($existing_permalink === $annotation_url || ($source !== '' && $existing_permalink === $source));
                    }
                    if ($same) {
                        $local_url = $existing_local_url;
                        $post_existed = true;
                        break;
                    }
                }
            }
            if (empty($local_url)) {
                $local_url = $this->newAnnotationAddress();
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

            $annotations[$subtype][$local_url] = $annotation;
            $this->annotations = $annotations;
            if (!$persist) {
                return true;
            }
            $this->saveAnnotations();

            \Idno\Core\Idno::site()->events()->triggerEvent('annotation/add/' . $subtype, array('annotation' => $annotation, 'object' => $this));

            return true;
        }

        /**
         * An address of this entity for a new annotation to be stored under, which no
         * annotation of it has. (It used to be made from the second and the text, so two
         * likes in one second had the same address and the second replaced the first.)
         *
         * @return string
         */
        protected function newAnnotationAddress()
        {
            do {
                $address = $this->getURL() . '/annotations/' . bin2hex(random_bytes(16));
            } while ($this->getAnnotation($address));

            return $address;
        }

        /**
         * Has the specified user annotated this entity?
         * @param $subtype
         * @param bool $owner_url
         * @return bool
         */
        function hasAnnotated($subtype, $owner_url = false)
        {
            if (!$owner_url) {
                if ($owner = Idno::site()->session()->currentUser()) {
                    $owner_url = $owner->getDisplayURL();
                }
            }
            if (!$owner_url) return false;
            if ($annotations = $this->getAnnotations($subtype)) {
                foreach ($annotations as $annotation) {
                    if ($annotation['owner_url'] == $owner_url) return true;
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
            if ($user = \Idno\Core\Idno::site()->session()->currentUser()) {
                if (!is_array($annotation)) {
                    $annotation = $this->getAnnotation($annotation);
                }
                if (!empty($annotation['owner_url'])) {
                    if ($annotation['owner_url'] == $user->getURL()) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Retrieve an annotation type via its id
         * @param type $uuid
         */
        function getAnnotationSubtype($uuid)
        {
            if (!empty($this->annotations) && is_array($this->annotations)) {
                foreach ($this->annotations as $subtype => $array) {
                    if (isset($array[$uuid]))
                        return $subtype;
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
            if (!empty($this->annotations) && is_array($this->annotations)) {
                foreach ($this->annotations as $subtype => $array) {
                    if (isset($array[$uuid])) {
                        return $array[$uuid];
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
                return self::rationalizeAnnotationSubArray($this->annotations[$subtype]);
            }

            return array();
        }

        /**
         * Retrieves all annotations associated with this object
         * @return array
         */
        function getAllAnnotations()
        {
            if (!empty($this->annotations) && is_array($this->annotations)) {
                return $this->annotations;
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
                return count($this->annotations[$subtype]);
            }

            return 0;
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
         * icons, etc are up to date. Only for annotations that were made on this site: one that arrived
         * from elsewhere says itself who wrote it, and is drawn with the name and picture stored with it,
         * whatever address it gives for its author.
         * @param $annotations_sub_array
         * @return mixed
         */
        static function rationalizeAnnotationSubArray($annotations_sub_array)
        {
            foreach ($annotations_sub_array as $annotations_sub_array_key => $annotation) {
                if (!self::isLocalAnnotation($annotations_sub_array_key, $annotation)) {
                    continue;
                }
                if (self::isLocalUUID($annotation['owner_url'])) {
                    if ($owner = self::getByUUID($annotation['owner_url'])) {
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
                        foreach ($annotation_type as $annotation) {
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
