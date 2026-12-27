<?php

namespace IdnoPlugins\Video {

    /**
     * Video as a kind of post you can start from the site's "new post" picker.
     *
     * It shares a link to a video on another service. It claims no IndieWeb post type of its own, because a
     * Micropub "video" is an uploaded file, which the Media plugin takes.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Video';
        public $category_title = 'Videos';
        public $entity_class = 'IdnoPlugins\\Video\\Video';

        // Micropub's "video" is an uploaded file, which the Media plugin takes
        public $indieWebContentType = array();

        /**
         * The heading of the form: "New video" for a new post, "Edit video" for one that is stored.
         *
         * @return string the translated heading
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New video');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit video');
        }

        // The form of a new video can be filled from the request: `url` is the address of the video
        /**
         * The form's variables: the post, and the address of the video taken from the request's `url` field.
         *
         * @return array<string, mixed> the variables for the form: `object` (the post) and `url` (the address of the video)
         */
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return ['object' => $entity, 'url' => $input('url')];
        }

        /**
         * The short line shown under this type in the new post picker.
         *
         * @return string the translated line
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Share a video link');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string the icon's name
         */
        function getIconName()
        {
            return 'video';
        }

    }

}
