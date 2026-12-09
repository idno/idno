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

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('What are you up to?');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit status update');
        }

        // The form of a reply or a share is filled from the request: the address replied to, the words, the tags
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return [
                'object' => $entity,
                'url'    => $input('url'),
                'body'   => $input('body'),
                'tags'   => $input('tags'),
            ];
        }

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Short update');
        }

        function getIconName()
        {
            return 'message-square';
        }

    }

}

