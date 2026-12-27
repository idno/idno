<?php

namespace IdnoPlugins\Like {

    /**
     * Bookmark as a kind of post you can start from the site's "new post" picker.
     *
     * It covers the three IndieWeb post types that are a link to someone else's page: bookmark, like and repost.
     */
    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Bookmark';
        public $category_title = 'Bookmarked pages';
        public $entity_class = 'IdnoPlugins\\Like\\Like';
        public $indieWebContentType = array('bookmark','like','repost');

        /**
         * The heading of the form: "New bookmark" for a new one, "Edit bookmark" for one that is stored.
         *
         * @param \Idno\Common\Entity $entity The bookmark whose form this is
         * @return string The heading, in the site's language
         */
        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New bookmark');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit bookmark');
        }

        /**
         * The form's variables: the bookmark, and the address from the request's `url` field.
         *
         * The form of a new bookmark also gets the title of the page at that address. The title is fetched
         * while the form is drawn, through the remote client because the address is one a member typed, and
         * never when the post object is built. Saving a bookmark that has no title fetches it once more
         * (see `Like::saveDataFromInput()`). A HEAD request draws no form, so it asks no other server
         * for a title.
         *
         * @param \Idno\Common\Entity $entity The bookmark whose form is drawn
         * @param \Closure            $input  Takes a field's name and gives the request's value for it as text, or null
         * @return array{object: \Idno\Common\Entity, url: mixed} The bookmark and the address from the request's `url` field
         */
        function formVariables(\Idno\Common\Entity $entity, \Closure $input)
        {
            $url = $input('url');
            if (empty($entity->_id) && $entity->pageTitle === null) {
                $entity->pageTitle = '';
                $page = \Idno\Core\Idno::site()->currentPage();
                // A HEAD draws no form, so it asks no other server for a title
                $head = $page instanceof \Idno\Legacy\ControllerPage && $page->context()->request()->isMethod('HEAD');
                if ($url !== null && $url !== '' && $entity instanceof \IdnoPlugins\Like\Like && !$head) {
                    // The other server may be slow: the member's other requests are not held up meanwhile (when no message waits in the session, which
                    // the page draws and clears after this)
                    if (empty(\Idno\Core\Idno::site()->session()->getMessages())) {
                        \Idno\Core\Idno::site()->session()->finishEarly();
                    }
                    $entity->pageTitle = $entity->getTitleFromURL($url);
                }
            }

            return ['object' => $entity, 'url' => $url];
        }

        /**
         * The short line shown under this type in the new post picker.
         *
         * @return string The line, in the site's language
         */
        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Save a link');
        }

        /**
         * The icon shown for this type in the new post picker (a Lucide icon name).
         *
         * @return string The name of the icon
         */
        function getIconName()
        {
            return 'bookmark';
        }

    }

}

