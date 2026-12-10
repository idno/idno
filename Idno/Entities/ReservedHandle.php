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
        const ACCESS = 'RESERVED_HANDLE';

        function save($overrideAccess = false)
        {
            $this->access = self::ACCESS;

            return parent::save($overrideAccess);
        }

        function canRead($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        function canEdit($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        protected static function isAdministrator($user_id = '')
        {
            $session = \Idno\Core\Idno::site()->session();
            if (empty($user_id)) {
                return $session->isLoggedOn() && $session->currentUser()->isAdmin();
            }
            $user = User::getByUUID($user_id);

            return $user && $user->isAdmin();
        }

        function getActivityStreamsObjectType()
        {
            return false;
        }

        function getTitle()
        {
            return (string) $this->display;
        }

        function getDescription()
        {
            return '';
        }

        function getURL()
        {
            return \Idno\Core\Idno::site()->config()->getURL() . 'admin/users';
        }

        function jsonSerialize(): mixed
        {
            return [];
        }

        /**
         * Runs $work with access ignored (what looks these records up is code that has decided who may ask).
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
         * @param string $key The normalised handle (AccountRegistry::normaliseHandle())
         */
        static function forKey($key)
        {
            if (!is_string($key) || $key === '') {
                return false;
            }

            return static::unrestricted(static fn () => static::getOne(['handle' => $key]));
        }

        /**
         * A page of them, newest first.
         *
         * @return ReservedHandle[]
         */
        static function page($limit, $offset)
        {
            return static::unrestricted(static fn () => static::get([], [], max(1, (int) $limit), max(0, (int) $offset))) ?: [];
        }

        /**
         * How many handles are reserved, as the viewer may count them: `count()` applies the viewer's access and ignores the ignore-access flag, so this
         * is the administrators' view (the Users page, which only an administrator reaches); for anyone else it is 0 although `page()` lists rows.
         */
        static function total(): int
        {
            return (int) static::count([]);
        }

        /**
         * Whether an account with this record id (or, for work queued before accounts were named by id, this public id) was deleted and its handle is
         * still reserved (the one lookup that is not by handle).
         */
        static function hasDeletedAccount($uuid)
        {
            if (!is_string($uuid) || $uuid === '') {
                return false;
            }

            // Accepts the record's public id until stored references are ids.
            return (bool) static::unrestricted(static fn () => static::getOne(['account_uuid' => $uuid]) ?: static::getOne(['account_id' => $uuid]));
        }

        /**
         * Puts the record id of the account beside the public id the reservation holds (the account's record is gone, so this is the only place the id
         * outlives it): work queued as the account is then dropped by the id it was queued with. Nothing changes for a handle reserved by another account.
         *
         * @param string $handle The handle as the account had it
         */
        static function rememberAccountId($handle, $uuid, $id)
        {
            $reserved = static::forKey(\Idno\Core\AccountRegistry::normaliseHandle((string) $handle));
            if ($reserved instanceof self && (string) $reserved->account_uuid === (string) $uuid && (string) $id !== '') {
                $reserved->account_id = (string) $id;
                $reserved->save(true);
            }
        }
    }

}
