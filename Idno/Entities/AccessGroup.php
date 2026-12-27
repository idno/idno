<?php

    /**
     * A named group of members that a post can be shared with (the "Friends" a note is limited to, say).
     *
     * The group keeps three lists of member record ids: `read` (who may see posts shared with the group), `write`
     * (who may post to it) and `admin` (who may change the group). The member who created the group is the owner
     * and may do all three. Its `access` property is `PUBLIC` for a group anyone can read.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    /**
     * A named group of members that a post can be shared with, with lists of who may read, write to and change it.
     */
    #[\Idno\Storage\Attribute\AsEntity('access_group')]
    class AccessGroup extends \Idno\Common\Entity
    {

        /**
         * Starts the `read`, `write` and `admin` lists. A group made by a signed-in member starts with that member
         * in all three; one made with nobody signed in starts with empty lists.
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
         * Can the member (or the signed-in member) read what is shared with this group?
         *
         * True for the owner, for anyone on the `read` list, and for everyone when the group's `access` is `PUBLIC`.
         * With no member given and nobody signed in, only a public group can be read.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when the member owns the group, is on its read list, or the group is public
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
         * Is the member (or the signed-in member) on one of the group's lists? Only the exact record id counts, and the
         * owner is not counted as a member unless the owner is on the list.
         *
         * @param  string $user_id The member's record id (optional: the signed-in member)
         * @param  string $access  Which list to look in: `read` (the default), `write` or `admin`
         * @return bool True when the record id is on the chosen list; false when nobody is given or signed in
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
         * Can the member (or the signed-in member) post to this group? True for the owner and for anyone on the
         * `write` list. With nobody signed in the answer is false.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when the member owns the group or is on its write list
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
         * Adds a member to one of the group's lists. The change is made on the object only: save() it to keep it.
         *
         * @param  string $user_id The member's record id (a public id is accepted, deprecated)
         * @param  string $access  Which list to add to: `read` (the default), `write` or `admin`
         * @return true|false False when no member of the site has that id, true when the member is on the list afterwards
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
         * Can the member (or the signed-in member) change this group, its lists included? True for the owner and for
         * anyone on the `admin` list. With nobody signed in the answer is false.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when the member owns the group or is on its admin list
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
         * Removes a member from one of the group's lists. The change is made on the object only: save() it to keep it.
         *
         * @param  string $user_id The member's record id
         * @param  string $access  Which list to remove from: `read` (the default), `write` or `admin`
         * @return true|false False when the member was not on the list, true when they were and are now removed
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
         * Gets the entities whose `access` is the given group.
         *
         * @param  mixed $access_group The group's id, or a level such as `PUBLIC`
         * @param  array $search       More search conditions, combined with the group
         * @param  array $fields       Which fields to return (none: all)
         * @param  int   $limit        How many to return
         * @param  int   $offset       How many to skip
         * @return array|boolean The entities found, or false when no group was given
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
