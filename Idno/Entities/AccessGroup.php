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
            if ((string) $this->getOwnerID() === (string) $user_id) {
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
            if (!empty($this->$access) && is_array($this->$access) && is_string($user_id) && $user_id !== '') {
                // (a list holds record ids: an entry that is not one names no member)
                return in_array($user_id, $this->$access, true);
            }

            return false;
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
            if ((string) $this->getOwnerID() === (string) $user_id) {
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
            // The member is listed by record id; a public id given by code is converted (see Entity::recordIdOfPublicId())
            $named = is_string($user_id) ? (self::recordIdOfPublicId($user_id, [User::class]) ?? $user_id) : $user_id;
            if (($user = \Idno\Core\Idno::site()->db()->getObject($named)) && ($user instanceof User)) {
                $member = (string) $user->getID();
                if ($member === '') {
                    return false;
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
            if ((string) $this->getOwnerID() === (string) $user_id) {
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
         * @param  string $user_id The user's record id
         * @return true|false
         */
        function removeMember($user_id, $access = 'read')
        {
            if (empty($this->$access) || !is_array($this->$access)) {
                return false;
            }
            // (a list holds record ids: an entry is removed when it is exactly the id given)
            $kept = array_values(array_filter($this->$access, static fn ($entry): bool => $entry !== $user_id));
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

                $search = array_merge($search, ['access' => $access_group]);

                return \Idno\Core\Idno::site()->db()->getObjects('', $search, $fields, $limit, $offset, static::$retrieve_collection);
            }

            return false;
        }

    }

}
