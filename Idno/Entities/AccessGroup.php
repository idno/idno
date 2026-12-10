<?php

    /**
     * Access group representation
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    #[\Idno\Storage\Attribute\AsEntity('access_group')]
    class AccessGroup extends \Idno\Common\Entity
    {

        /**
         * On initial creation, make sure access groups have a members property
         *
         * @return mixed
         */
        function __construct()
        {
            if (\Idno\Core\Idno::site()->session()->currentUser()) {
                $this->read  = array(\Idno\Core\Idno::site()->session()->currentUser()->getID());
                $this->write = array(\Idno\Core\Idno::site()->session()->currentUser()->getID());
                $this->admin = array(\Idno\Core\Idno::site()->session()->currentUser()->getID());
            } else {
                $this->read  = [];
                $this->write = [];
                $this->admin = [];
            }

            return parent::__construct();
        }

        /**
         * Can the specified user (or the currently logged-in user) access
         * content in this access group?
         *
         * @param  string $user_id The user ID (optional)
         * @return true|false
         */
        function canRead($user_id = '')
        {
            if (empty($user_id)) {
                if (!($current = \Idno\Core\Idno::site()->session()->currentUser())) {
                    return $this->access == 'PUBLIC';
                }
                $user_id = $current->getID();
            }
            if ($this->getOwnerID() == $user_id || $this->namesOwner($user_id)) { // Accepts the record's public id until stored references are ids.
                return true;
            }
            if ($this->isMember($user_id)) {
                return true;
            }
            if ($this->access == 'PUBLIC') {
                return true;
            }

            return false;
        }

        /**
         * Is the specified user (or the currently logged-in user) a member
         * of this access group?
         *
         * @param  type $user_id
         * @return type
         */
        function isMember($user_id = '', $access = 'read')
        {
            if (empty($user_id)) {
                if (!($current = \Idno\Core\Idno::site()->session()->currentUser())) {
                    return false;
                }
                $user_id = $current->getID();
            }
            if (!empty($this->$access) && is_array($this->$access)) {
                if (array_search($user_id, $this->$access) !== false) {
                    return true;
                }
                // Accepts the record's public id until stored references are ids.
                if ($member = $this->recordOf($user_id)) {
                    foreach ($this->$access as $entry) {
                        if ($member->refersTo($entry)) {
                            return true;
                        }
                    }
                }
            }

            return false;
        }

        /**
         * The user a value names (the one logged on, or the record the value is the id or public id of), or false.
         *
         * @param  mixed $value
         * @return User|false
         */
        private function recordOf($value)
        {
            // Accepts the record's public id until stored references are ids.
            if (!is_string($value) || $value === '') {
                return false;
            }
            $current = \Idno\Core\Idno::site()->session()->currentUser();
            if ($current && $current->refersTo($value)) {
                return $current;
            }

            $found = User::getByUUID($value);

            return $found instanceof User ? $found : false;
        }

        /**
         * The stored record of the user a value names, whoever may read it; null when it names none.
         *
         * @param  string $value
         * @return array<string, mixed>|null
         */
        private function memberRecord($value)
        {
            $records = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);

            return $records->findByUuid('entities', $value) ?? (strpos($value, '/') === false ? $records->findById('entities', $value) : null);
        }

        /**
         * Whether the value names the owner of this group.
         *
         * @param  mixed $value
         * @return bool
         */
        private function namesOwner($value): bool
        {
            // Accepts the record's public id until stored references are ids.
            $owner = $this->getOwnerID();
            if (!is_string($owner) || $owner === '' || ($member = $this->recordOf($value)) === false) {
                return false;
            }

            return $member->refersTo($owner);
        }

        /**
         * Can the specified user (or the currently logged-in user) publish
         * content to this access group?
         *
         * @param  string $user_id The user ID (optional)
         * @return true|false
         */
        function canPublish($user_id = '')
        {
            if (empty($user_id)) {
                if (!($current = \Idno\Core\Idno::site()->session()->currentUser())) {
                    return false;
                }
                $user_id = $current->getID();
            }
            if ($this->getOwnerID() == $user_id || $this->namesOwner($user_id)) { // Accepts the record's public id until stored references are ids.
                return true;
            }
            if ($this->isMember($user_id, 'write')) {
                return true;
            }

            return false;
        }

        /**
         * Adds a specified user to the access group
         *
         * @param  string $user_id The user's record id (a public id is accepted, deprecated)
         * @return true|false
         */
        function addMember($user_id, $access = 'read')
        {
            if (($user = \Idno\Core\Idno::site()->db()->getObject($user_id)) && ($user instanceof User)) {
                // The member is listed by record id; a public id given by code is converted (see Entity::recordIdOfPublicId())
                $member = (string) $user->getID();
                if ($member === '') {
                    return false;
                }
                if ($member !== $user_id) {
                    self::recordIdOfPublicId($user_id, [User::class]);
                }
                if (!is_array($this->$access)) {
                    $this->$access = [];
                }
                if (!$this->isMember($member, $access)) {
                    $list = $this->$access;
                    array_push($list, $member);
                    $this->$access = array_values(array_unique($list));
                }

                return true;
            }
            return false;
        }

        /**
         * Can the specified user (or the currently logged-in user) administer
         * this access group?
         *
         * @param  string $user_id The user ID (optional)
         * @return true|false
         */
        function canEdit($user_id = '')
        {
            if (empty($user_id)) {
                if (!($current = \Idno\Core\Idno::site()->session()->currentUser())) {
                    return false;
                }
                $user_id = $current->getID();
            }
            if ($this->getOwnerID() == $user_id || $this->namesOwner($user_id)) { // Accepts the record's public id until stored references are ids.
                return true;
            }
            if ($this->isMember($user_id, 'admin')) {
                return true;
            }

            return false;
        }

        /**
         * Removes a specified user from the access group
         *
         * @param  string $user_id The user UUID
         * @return true|false
         */
        function removeMember($user_id, $access = 'read')
        {
            if (empty($this->$access) || !is_array($this->$access)) {
                return false;
            }
            $key = array_search($user_id, $this->$access);
            // Accepts the record's public id until stored references are ids.
            // (the member's record is read from the store, not loaded as the caller: one the caller may not read, a closed account, still has both its values removed)
            $record = is_string($user_id) && $user_id !== '' ? $this->memberRecord($user_id) : null;
            $id = is_array($record) && is_string($record['_id'] ?? null) ? $record['_id'] : '';
            $public = is_array($record) && is_string($record['uuid'] ?? null) ? $record['uuid'] : '';
            $kept = [];
            foreach ($this->$access as $position => $entry) {
                if ($position === $key || (is_string($entry) && $entry !== '' && (($id !== '' && $entry === $id) || ($public !== '' && strcasecmp($entry, $public) === 0)))) {
                    continue;
                }
                $kept[] = $entry;
            }
            if (count($kept) === count($this->$access)) {
                return false;
            }
            $this->$access = $kept;

            return true;
        }

        /**
         * Get entities by access group.
         *
         * @param  mixed $access_group
         * @param  type  $search
         * @param  type  $fields
         * @param  type  $limit
         * @param  type  $offset
         * @return boolean
         */
        static function getByAccessGroup($access_group, $search = array(), $fields = array(), $limit = 10, $offset = 0)
        {
            if (!empty($access_group)) {

                // Accepts the record's public id until stored references are ids.
                $group  = is_string($access_group) ? (static::getByID($access_group) ?: static::getByUUID($access_group)) : null;
                $values = $group instanceof self ? array_values(array_unique(array_filter([$group->getID(), $group->getUUID()]))) : [$access_group];
                $search = array_merge($search, ['access' => count($values) > 1 ? ['$in' => $values] : $values[0]]);

                return \Idno\Core\Idno::site()->db()->getObjects('', $search, $fields, $limit, $offset, static::$retrieve_collection);
            }

            return false;
        }

    }

}
