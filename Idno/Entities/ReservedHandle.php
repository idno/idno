<?php

    /**
     * A username kept back because the account that had it was deleted
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    /**
     * The handle of an account that was deleted, kept back so that nobody registers it (and is taken for the member who had it: an annotation is tied to its
     * author by the profile address, which is made of the handle, and an ActivityPub actor is its address) until an administrator releases it.
     *
     * A record of its own in the `entities` collection, found by its `handle` (the normalised handle, in the index `User` already declares for that field, so no
     * index is created): only when an account is created or renamed, and on the Users page. For administrators alone, as an invitation is: its access is a value no
     * group matches, it serialises to nothing and is in no listing, feed or export of posts.
     */
    #[\Idno\Storage\Attribute\AsEntity('reserved_handle')]
    #[\Idno\Storage\Attribute\IndexedField('handle')]
    class ReservedHandle extends \Idno\Common\Entity
    {
        /** An access value no group matches, so only administrators see these records */
        const ACCESS = 'RESERVED_HANDLE';

        /**
         * Saves the record as administrators-only.
         *
         * @param  bool $overrideAccess True to skip the check that the signed-in member may edit it
         * @return mixed What Entity::save() returns
         */
        function save($overrideAccess = false)
        {
            $this->access = self::ACCESS;

            return parent::save($overrideAccess);
        }

        /**
         * Only an administrator may read a reserved handle.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when the member is an administrator
         */
        function canRead($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        /**
         * Only an administrator may release (delete) a reserved handle.
         *
         * @param  string $user_id The member's record id (optional)
         * @return bool True when the member is an administrator
         */
        function canEdit($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        /**
         * Is the member (or the signed-in member) an administrator?
         *
         * @param  string $user_id The member's record id (optional: the signed-in member)
         * @return bool True when the member is an administrator
         */
        protected static function isAdministrator($user_id = '')
        {
            $session = \Idno\Core\Idno::site()->session();
            if (empty($user_id)) {
                return $session->isLoggedOn() && $session->currentUser()->isAdmin();
            }
            $user = User::getByIdCached($user_id);

            return $user && $user->isAdmin();
        }

        /**
         * A reserved handle is no content, so it is never federated.
         *
         * @return bool Always false
         */
        function getActivityStreamsObjectType()
        {
            return false;
        }

        /**
         * The handle as the deleted account wrote it.
         *
         * @return string The handle with the capitals and punctuation the account used
         */
        function getTitle()
        {
            return (string) $this->display;
        }

        /**
         * A reserved handle has no description.
         *
         * @return string Always empty
         */
        function getDescription()
        {
            return '';
        }

        /**
         * A reserved handle has no page of its own, so its address is the administrators' Users page.
         *
         * @return string The address of the Users page of the admin area
         */
        function getURL()
        {
            return \Idno\Core\Idno::site()->config()->getURL() . 'admin/users';
        }

        /**
         * Nothing of a reserved handle is serialised.
         *
         * @return array Always empty
         */
        function jsonSerialize(): mixed
        {
            return [];
        }

        /**
         * Runs $work with access ignored (what looks these records up is code that has decided who may ask). The
         * previous setting comes back afterwards, even when $work throws.
         *
         * @param  callable $work The lookup or change to run, with no access checks on the database while it runs
         * @return mixed What $work returns
         */
        static function unrestricted(callable $work)
        {
            $db     = \Idno\Core\Idno::site()->db();
            $before = $db->getIgnoreAccess();
            $db->setIgnoreAccess(true);
            try {
                return $work();
            } finally {
                $db->setIgnoreAccess($before);
            }
        }

        /**
         * Finds the reservation of a handle.
         *
         * @param  string $key The normalised handle (AccountRegistry::normaliseHandle())
         * @return ReservedHandle|false False when the handle is not reserved or the key is not a non-empty string
         */
        static function forKey($key)
        {
            if (!is_string($key) || $key === '') {
                return false;
            }

            return static::unrestricted(static fn () => static::getOne(['handle' => $key]));
        }

        /**
         * A page of reserved handles, newest first.
         *
         * @param  int $limit  How many to return (at least 1)
         * @param  int $offset How many to skip
         * @return ReservedHandle[] The reservations of the page; empty when there are none
         */
        static function page($limit, $offset)
        {
            return static::unrestricted(static fn () => static::get([], [], max(1, (int) $limit), max(0, (int) $offset))) ?: [];
        }

        /**
         * How many handles are reserved, as the viewer may count them: `count()` applies the viewer's access and ignores the ignore-access flag, so this
         * is the administrators' view (the Users page, which only an administrator reaches); for anyone else it is 0 although `page()` lists rows.
         *
         * @return int The number of reserved handles the viewer can count
         */
        static function total(): int
        {
            return (int) static::count([]);
        }

        /**
         * Whether an account with this record id was deleted and its handle is still reserved (the one lookup that is not by handle).
         *
         * @param  string $id The deleted account's record id
         * @return bool True when a reservation holds that account id; false for anything but a non-empty string
         */
        static function hasDeletedAccount($id)
        {
            if (!is_string($id) || $id === '') {
                return false;
            }

            return (bool) static::unrestricted(static fn () => static::getOne(['account_id' => $id]));
        }
    }

}
