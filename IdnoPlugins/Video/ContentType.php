<?php

namespace IdnoPlugins\Video {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Video';
        public $category_title = 'Videos';
        public $entity_class = 'IdnoPlugins\\Video\\Video';

        // Micropub's "video" is an uploaded file, which the Media plugin takes
        public $indieWebContentType = array();

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New video');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit video');
        }

        // The form of a new video can be filled from the request: `url` is the address of the video
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return ['object' => $entity, 'url' => $input('url')];
        }

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Share a video link');
        }

        function getIconName()
        {
            return 'video';
        }

    }

}
