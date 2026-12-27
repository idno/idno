<?php

namespace IdnoPlugins\Event {

    /**
     * The RSVP as a kind of post. It is not in the main picker: you start one from an event, which gives the form the event's address.
     */
    class RSVPContentType extends \Idno\Common\ContentType
    {

        public $title = 'RSVP';
        public $entity_class = 'IdnoPlugins\\Event\\RSVP';
        public $logo = '<i class="icon-calendar"></i>';
        public $indieWebContentType = array('rsvp');

        // The RSVP's form is a whole form, not drawn in the edit wrapper
        protected $editWrapper = false;

        /**
         * The icon shown for this type (a Lucide icon name).
         *
         * @return string the icon's name
         */
        function getIconName()
        {
            return 'calendar-check';
        }

        /**
         * The heading of the form: "New RSVP" for a new one, "Edit RSVP" for one that is stored.
         *
         * @return string the translated title
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New RSVP');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit RSVP');
        }

        /**
         * The form's variables: the RSVP, and the address of the event it answers, taken from the request's `url` field.
         *
         * @return array<string, mixed> the variables the form is drawn with: `object` (the RSVP) and `url` (the event's address, or null when the request has none)
         */
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return ['object' => $entity, 'url' => $input('url')];
        }

    }

}

