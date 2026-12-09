<?php

namespace IdnoPlugins\Photo {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Photo';
        public $category_title = 'Photos';
        public $entity_class = 'IdnoPlugins\\Photo\\Photo';
        public $indieWebContentType = array('photo','picture');

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Upload a picture');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit picture details');
        }

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Image post');
        }

        function getIconName()
        {
            return 'image';
        }

    }

}

