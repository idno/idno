<?php

namespace IdnoPlugins\Event {

    class RSVPContentType extends \Idno\Common\ContentType
    {

        public $title = 'RSVP';
        public $entity_class = 'IdnoPlugins\\Event\\RSVP';
        public $logo = '<i class="icon-calendar"></i>';
        public $indieWebContentType = array('rsvp');

        // The RSVP's form is a whole form, not drawn in the edit wrapper
        protected $editWrapper = false;

        function getIconName()
        {
            return 'calendar-check';
        }

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New RSVP');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit RSVP');
        }

        // The form is filled from the address of the event the member is answering
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return ['object' => $entity, 'url' => $input('url')];
        }

    }

}

