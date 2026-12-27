<?php

namespace IdnoPlugins\Status {

    /**
     * Status update as a kind of post you can start from the site's "new post" picker.
     *
     * It covers the IndieWeb post types note and reply. Stored `Reply` posts are listed with status updates,
     * and the older category name "Replies" finds them too.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Status update';
        public $category_title = 'Status updates';
        public $entity_class = 'IdnoPlugins\\Status\\Status';
        public $indieWebContentType = array('note', 'reply');

        // A reply is a status update with an address it replies to: replies stored as their own class are status updates too, and
        // the addresses and stored choices that named "Replies" name status updates
        public $listedClasses = array('IdnoPlugins\\Status\\Reply');
        public $categoryTitleAliases = array('Replies');

        /**
         * The heading of the form: a question for a new status update, "Edit status update" for one that is stored.
         *
         * @return string The heading, in the site's language
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('What are you up to?');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit status update');
        }

        /**
         * The form's variables: the post, plus the address replied to, the words and the tags taken from the request, so a link such as a reply or share button can start a filled-in form.
         *
         * @return array<string, mixed> The variables of the form's template, by name
         */
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            return [
                'object' => $entity,
                'url'    => $input('url'),
                'body'   => $input('body'),
                'tags'   => $input('tags'),
            ];
        }

        /**
         * The short line shown under this type in the new post picker.
         *
         * @return string The line, in the site's language
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Short update');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string The name of the icon
         */
        function getIconName()
        {
            return 'message-square';
        }

    }

}

