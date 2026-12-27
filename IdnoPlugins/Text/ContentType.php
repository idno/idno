<?php

namespace IdnoPlugins\Text {

    /**
     * Long-form post as a kind of post you can start from the site's "new post" picker.
     *
     * It covers the IndieWeb post types article and entry.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Post';
        public $category_title = 'Posts';
        public $entity_class = 'IdnoPlugins\\Text\\Entry';
        public $logo = '<i class="icon-align-left"></i>';
        public $indieWebContentType = array('article','entry');

        /**
         * The heading of the form: "Write a post" for a new one, "Edit post" for one that is stored.
         *
         * @return string the translated title
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Write a post');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit post');
        }

        /**
         * The short line shown under this type in the new post picker.
         *
         * @return string the translated description
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Long-form post');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string the icon's name
         */
        function getIconName()
        {
            return 'newspaper';
        }

    }

}

