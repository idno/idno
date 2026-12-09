<?php

namespace IdnoPlugins\Event {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Event';
        public $category_title = 'Events';
        public $entity_class = 'IdnoPlugins\\Event\\Event';
        public $logo = '<i class="icon-calendar"></i>';
        public $indieWebContentType = array('event');

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Write an event');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit event');
        }

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Date & location');
        }

        function getIconName()
        {
            return 'calendar';
        }

    }

}

