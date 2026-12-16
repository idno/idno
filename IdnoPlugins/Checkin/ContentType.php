<?php

namespace IdnoPlugins\Checkin {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Location';
        public $category_title = 'Locations';
        public $entity_class = 'IdnoPlugins\\Checkin\\Checkin';
        public $indieWebContentType = array('checkin');

        // The check-in's form is a whole form, not drawn in the edit wrapper
        protected $editWrapper = false;

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Where are you?');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit check-in');
        }

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Share location');
        }

        function getIconName()
        {
            return 'map-pin';
        }

    }

}
