<?php

namespace IdnoPlugins\Media {

    /**
     * Audio and video as a kind of post you can start from the site's "new post" picker.
     *
     * It covers the IndieWeb post types media, audio and video.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Audio';
        public $category_title = 'Audio';
        public $entity_class = 'IdnoPlugins\\Media\\Media';
        public $indieWebContentType = array('media','audio','video');

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string The name of the icon
         */
        function getIconName()
        {
            return 'music';
        }

        /**
         * The heading of the form: "Upload audio" for a new post, "Edit audio details" for one that is stored.
         *
         * @return string The heading, in the site's language
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Upload audio');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit audio details');
        }

    }

}
