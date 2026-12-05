<?php

namespace IdnoPlugins\IndiePub\Entities {

    /**
     * The state of the one pass that indexes the access tokens stored before the index existed (see `Service\Tokens`): one record with a fixed uuid,
     * which the database keeps once, so only one request can start the pass. It holds how far the pass has got (`offset`, members read), when it last
     * showed a sign of life (`started`), and whether it is done (`done`). A pass whose request died is taken over from where it stopped.
     *
     * It belongs to no member. Nothing of it is serialised.
     */
    #[\Idno\Storage\Attribute\AsEntity('indiepub_token_index_pass')]
    class TokenIndexPass extends \Idno\Common\Entity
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
