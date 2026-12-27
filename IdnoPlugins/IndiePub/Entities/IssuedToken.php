<?php

namespace IdnoPlugins\IndiePub\Entities {

    /**
     * One entry of the index that finds the member an IndieAuth access token was issued to, without reading every member. It holds the SHA-256 of the
     * token (never the token), the member's uuid, the app and the scope. The member's own list of tokens (`indieauth_tokens`) stays the truth: an
     * entry only says where to look, and an entry that list does not confirm is deleted when it is found (see `Service\Tokens`).
     *
     * The member owns the entry and its access is the member's uuid, so only the member and administrators can read it. Nothing of it is serialised,
     * and so nothing of it is in an export's JSON (the records of the site's archive still hold it, as they hold the member's list).
     */
    #[\Idno\Storage\Attribute\AsEntity('indiepub_issued_token')]
    #[\Idno\Storage\Attribute\IndexedField('key_hash')]
    class IssuedToken extends \Idno\Common\Entity
    {

        /**
         * This record is kept for the site and is not shown, so it has no title.
         *
         * @return string Always an empty string
         */
        function getTitle()
        {
            return '';
        }

        /**
         * This record is not shown, so it has no description.
         *
         * @return string Always an empty string
         */
        function getDescription()
        {
            return '';
        }

        /**
         * It is not a post, so it has no activity stream type.
         *
         * @return false Always false
         */
        function getActivityStreamsObjectType()
        {
            return false;
        }

        /**
         * Nothing of the record is exported or shown as JSON.
         */
        public function jsonSerialize(): mixed
        {
            return [];
        }
    }

}
