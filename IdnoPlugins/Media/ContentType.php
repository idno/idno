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

    }

}
