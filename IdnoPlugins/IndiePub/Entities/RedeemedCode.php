<?php

namespace IdnoPlugins\IndiePub\Entities {

    /**
     * The mark that an IndieAuth authorization code has been redeemed. Its uuid is made from the SHA-256 of the code, and the database keeps every
     * uuid once, so of two requests that redeem the same code at the same moment only one can write the mark: the other is refused, whatever either
     * read of the member's list of codes (see `Service\Codes`). A mark is kept for as long as a code can be redeemed, and removed afterwards.
     *
     * The member owns it and its access is the member's uuid. Nothing of it is serialised.
     */
    #[\Idno\Storage\Attribute\AsEntity('indiepub_redeemed_code')]
    class RedeemedCode extends \Idno\Common\Entity
    {

        /**
         * This record is kept for the site and is not shown, so it has no title.
         *
         * @return string always empty
         */
        function getTitle()
        {
            return '';
        }

        /**
         * This record is not shown, so it has no description.
         *
         * @return string always empty
         */
        function getDescription()
        {
            return '';
        }

        /**
         * It is not a post, so it has no activity stream type.
         *
         * @return false always: there is no type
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
