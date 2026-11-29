<?php

namespace IdnoPlugins\Status {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Status update';
        public $category_title = 'Status updates';
        public $entity_class = 'IdnoPlugins\\Status\\Status';
        public $indieWebContentType = array('note', 'reply');

        // A reply is a status update with an address it replies to: replies stored as their own class are status updates too, and
        // the addresses and stored choices that named "Replies" name status updates
        public $listedClasses = array('IdnoPlugins\\Status\\Reply');
        public $categoryTitleAliases = array('Replies');

        function getDescription()
        {
            return 'Short update';
        }

        function getIconName()
        {
            return 'message-square';
        }

    }

}

