<?php

namespace IdnoPlugins\Like {

    class ContentType extends \Idno\Common\ContentType
    {

        public $title = 'Bookmark';
        public $category_title = 'Bookmarked pages';
        public $entity_class = 'IdnoPlugins\\Like\\Like';
        public $indieWebContentType = array('bookmark','like','repost');

        function formTitle(\Idno\Common\Entity $entity)
        {
            if (empty($entity->_id)) {
                return \Idno\Core\Idno::site()->language()->_('New bookmark');
            }

            return \Idno\Core\Idno::site()->language()->_('Edit bookmark');
        }

        // The form of a new bookmark is filled from the request: the address, and the title of the page at that address. The title is fetched here, by
        // drawing the form (the address is one a member typed, so the remote client fetches it), and never by building the post object. Saving a bookmark with no
        // title still fetches it once more (Like::saveDataFromInput(), as it always did), by the same remote client.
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

        function getDescription()
        {
            return \Idno\Core\Idno::site()->language()->_('Save a link');
        }

        function getIconName()
        {
            return 'bookmark';
        }

    }

}

