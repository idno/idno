<?php

namespace IdnoPlugins\Media {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Audio';
        public $category_title = 'Audio';
        public $entity_class = 'IdnoPlugins\\Media\\Media';
        public $indieWebContentType = array('media','audio','video');

        function getIconName()
        {
            return 'music';
        }

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('Upload audio');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit audio details');
        }

    }

}
