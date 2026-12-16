<?php

namespace IdnoPlugins\Text {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Post';
        public $category_title = 'Posts';
        public $entity_class = 'IdnoPlugins\\Text\\Entry';
        public $logo = '<i class="icon-align-left"></i>';
        public $indieWebContentType = array('article','entry');

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Write a post');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit post');
        }

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Long-form post');
        }

        function getIconName()
        {
            return 'newspaper';
        }

    }

}

