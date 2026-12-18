<?php

namespace IdnoPlugins\Status {

    /**
     * A reply saved as its own post type by an earlier version of Idno.
     *
     * It is a status update whose `inreplyto` holds the address it answers. New replies are saved as `Status`
     * posts, so you only meet this class in stored data.
     */
    #[\Idno\Storage\Attribute\AsEntity('status_reply')]
    class Reply extends \IdnoPlugins\Status\Status
    {

        /**
         * Marks the feed item as a reply, with the address it replies to.
         */
        function getMetadataForFeed()
        {
            return array(
                'type' => 'reply',
                'in-reply-to' => $this->inreplyto
            );
        }

    }

}
