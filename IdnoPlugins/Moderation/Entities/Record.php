<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Entities {

    /**
     * What the three kinds of moderation record (case, report, log entry) have in common: only administrators can read them, whatever the route.
     *
     * Their access is a word no access group matches, so the database gives them to nobody but an administrator, and canRead() says the same for the
     * pages that load an entity by its id. They belong to no member (the owner is the word too): deleting a member's account must not delete the
     * record of a report. The plugin's own lookups go through `Service\Records`, which reads them whoever is signed in; what it returns is shown to
     * administrators only. Their references (the reported post, the member a case is about, who reported, who acted) are record ids.
     */
    abstract class Record extends \Idno\Common\Entity implements \Idno\Portability\ExportRestricted
    {
        const ACCESS = 'MODERATION';

        /**
         * Saves the record for administrators only: it belongs to no member, it gets an address that holds no words from a report, and it is saved whoever is signed in.
         *
         * @param bool $overrideAccess ignored: a moderation record is always saved as if true
         * @return string|false the record id, or false when nothing was saved
         */
        function save($overrideAccess = true)
        {
            $this->access = self::ACCESS;
            // (the word, as the upgrade leaves a 1.9 site's records: they belong to the site, not to a member)
            $this->owner = self::ACCESS;
            $this->setPublishStatus('published');
            if (empty($this->slug)) {
                // No words from a report may end up in an address
                $this->slug = 'moderation-' . bin2hex(random_bytes(12));
            }

            return parent::save(true);
        }

        /**
         * Only administrators can read a moderation record.
         *
         * @param string $user_id a member's record id; empty for the signed-in member
         * @return bool true when that member is an administrator
         */
        function canRead($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        /**
         * Only administrators can change a moderation record.
         *
         * @param string $user_id a member's record id; empty for the signed-in member
         * @return bool true when that member is an administrator
         */
        function canEdit($user_id = '')
        {
            return static::isAdministrator($user_id);
        }

        /**
         * Whether the member is an administrator: the signed-in member when no id is given, else the member with that record id.
         *
         * @param string $user_id a member's record id; empty for the signed-in member
         * @return bool true when the member is an administrator; false when nobody is signed in or the id names nobody
         */
        protected static function isAdministrator($user_id = '')
        {
            $session = \Idno\Core\Idno::site()->session();
            if (empty($user_id)) {
                return $session->isLoggedOn() && $session->currentUser()->isAdmin();
            }
            $user = \Idno\Entities\User::getByIdCached($user_id);

            return $user && $user->isAdmin();
        }

        /**
         * An administrator never sees a record about themselves (the member reported, or the author of what was reported), and so does not find it in the
         * archive of the site they export on its pages either.
         */
        public function isHiddenFromExportBy(string $administratorId): bool
        {
            return $administratorId !== '' && (string) $this->subject_uuid === $administratorId;
        }

        /**
         * A moderation record is not a post, so it has no title.
         *
         * @return string always empty
         */
        function getTitle()
        {
            return '';
        }

        /**
         * A moderation record is not a post, so it has no description.
         *
         * @return string always empty
         */
        function getDescription()
        {
            return '';
        }

        /**
         * A moderation record is never federated or put in a feed, so it has no activity stream type.
         *
         * @return false always: the record is not content
         */
        function getActivityStreamsObjectType()
        {
            return false; // Not content: never federated, never in a feed
        }

        /**
         * The address of the moderation queue. A record has no page of its own.
         *
         * @return string the address of the moderation queue
         */
        function getURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'admin/moderation/';
        }

        /**
         * Nothing of a moderation record is shown as JSON.
         */
        public function jsonSerialize(): mixed
        {
            return [];
        }
    }

}
