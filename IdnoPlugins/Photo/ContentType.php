<?php

namespace IdnoPlugins\Photo {

    /**
     * Photo as a kind of post you can start from the site's "new post" picker.
     *
     * It covers the IndieWeb post types photo and picture.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Photo';
        public $category_title = 'Photos';
        public $entity_class = 'IdnoPlugins\\Photo\\Photo';
        public $indieWebContentType = array('photo','picture');

        /**
         * The heading of the form: "Upload a photo" for a new post, "Edit photo details" for one that is stored.
         *
         * @return string The heading, translated
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Upload a photo');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit photo details');
        }

        /**
         * The short line shown under this type in the new post picker.
         *
         * @return string The line, translated
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Image post');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string The icon's name
         */
        function getIconName()
        {
            return 'image';
        }

    }

}

