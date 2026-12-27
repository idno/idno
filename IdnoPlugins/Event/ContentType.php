<?php

namespace IdnoPlugins\Event {

    /**
     * The event as a kind of post you can start from the site's "new post" picker.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Event';
        public $category_title = 'Events';
        public $entity_class = 'IdnoPlugins\\Event\\Event';
        public $logo = '<i class="icon-calendar"></i>';
        public $indieWebContentType = array('event');

        /**
         * The heading of the form: "New event" for a new one, "Edit event" for one that is stored.
         *
         * @return string the heading, translated
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New event');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit event');
        }

        /**
         * The short line shown under this type in the new post picker.
         *
         * @return string the line, translated
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Date & location');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string the icon name, `calendar`
         */
        function getIconName()
        {
            return 'calendar';
        }

    }

}

