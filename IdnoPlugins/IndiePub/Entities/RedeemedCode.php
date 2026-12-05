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

        function getTitle()
        {
            return '';
        }

        function getDescription()
        {
            return '';
        }

        function getActivityStreamsObjectType()
        {
            return false;
        }

        public function jsonSerialize(): mixed
        {
            return [];
        }
    }

}
