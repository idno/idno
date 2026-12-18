<?php

namespace IdnoPlugins\Checkin {

    /**
     * The check-in as a kind of post you can start from the site's "new post" picker.
     *
     * It names the stored class (`Checkin`) and the form's headings. The form is a whole page of its own,
     * so it is not drawn inside the usual edit wrapper.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Location';
        public $category_title = 'Locations';
        public $entity_class = 'IdnoPlugins\\Checkin\\Checkin';
        public $indieWebContentType = array('checkin');

        // The check-in's form is a whole form, not drawn in the edit wrapper
        protected $editWrapper = false;

        /**
         * The heading of the form: a question for a new check-in, "Edit check-in" for one that is stored.
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Where are you?');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit check-in');
        }

        /**
         * The short line shown under this type in the new post picker.
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Share location');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         */
        function getIconName()
        {
            return 'map-pin';
        }

    }

}
