<?php

namespace IdnoPlugins\StaticPages {

    use Idno\Common\Entity;
    use Idno\Entities\User;

    /**
     * A static page: a standalone page with a title and a body, in a category, written by an administrator.
     *
     * The stored fields that matter are `title`, `body` (HTML, cleaned when it is read), `category` (one of the
     * categories the administrator made, or "No Category"), `priority` (the page's place in its category, the
     * highest first), `forward_url` (an address to send visitors to instead of showing the page) and `hide_title`.
     * The page's address uses its slug under `/pages/`.
     *
     * It is part of the site, so it is not federated and not written to AT Protocol, and only administrators can
     * change it.
     */
    #[\Idno\Storage\Attribute\AsEntity('static_page')]
    #[\Idno\Storage\Attribute\IndexedField('category')]
    class StaticPage extends Entity
    {

        /**
         * The page's title, or "Untitled" when it has none.
         *
         * @return string the title
         */
        function getTitle()
        {
            if (!empty($this->title)) {
                return $this->title;
            }

            return \Idno\Core\Idno::site()->language()->_('Untitled');
        }

        /**
         * The page's body as HTML, cleaned the way a post's is, because feeds, JSON and the page's description are made from it.
         *
         * @return string the cleaned HTML, or an empty string when the page has no body
         */
        function getDescription()
        {
            if (!empty($this->body)) {
                // (cleaned like a post's body: feeds, JSON and the page's description are made from it)
                return \Idno\Core\Idno::site()->template()->sanitize_html((string) $this->body);
            }

            return '';
        }

        /**
         * The page's place in its category: a higher number comes first. A page that was never put in order has 0.
         *
         * @return int|string the stored priority, or 0 when there is none
         */
        function getPriority()
        {
            if (!empty($this->priority)) {
                return $this->priority;
            }

            return 0;
        }

        /**
         * The address that makes this page the home page.
         *
         * @return string the address
         */
        function getSetAsHomepageURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $this->getClassSelector() . '/homepage/set/' . $this->getID();
        }

        /**
         * The address that stops this page being the home page.
         *
         * @return string the address
         */
        function getClearHomepageURL()
        {
            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $this->getClassSelector() . '/homepage/clear/' . $this->getID();
        }

        /**
         * Whether this page is the site's home page now.
         *
         * @return bool true when the home page is this page
         */
        function isHomepage()
        {
            if ($staticpages = \Idno\Core\Idno::site()->plugins()->get('StaticPages')) {
                return $staticpages->getCurrentHomepageId() == $this->getID();
            }
            return false;
        }

        /**
         * A static page is an `article` in the activity stream.
         *
         * @return string always `article`
         */
        function getActivityStreamsObjectType()
        {
            return 'article';
        }

        /**
         * A static page is part of the site, not a post: it is not written to the member's AT Protocol account.
         */
        function asAtProtoSource(array $source): ?array
        {
            return null;
        }

        /**
         * A static page is part of the site, not a post: it is not announced to other servers.
         */
        function asActivityPubObject(array $object): ?array
        {
            return null;
        }

        /**
         * The address of the page: one set on it, its canonical one, or `/pages/<slug>`. A page that has no slug yet answers with the address of its form (the edit form for a new page, or its `view` address).
         *
         * @return string the address
         */
        function getURL()
        {

            // If we have a URL override, use it
            if (!empty($this->url)) {
                return $this->url;
            }

            if (!empty($this->canonical)) {
                return $this->canonical;
            }

            // If a slug has been set, use it
            if ($slug = $this->getSlug()) {
                return \Idno\Core\Idno::site()->config()->getURL() . 'pages/' . $slug;
            }

            $new = false;
            if ($args = func_get_args()) {
                if ($args[0] === true) {
                    $new = true;
                }
            }

            $id = $this->getID();
            if (!$new && !empty($id)) {
                return \Idno\Core\Idno::site()->config()->getDisplayURL() . 'view/' . $id;
            }

            return \Idno\Core\Idno::site()->config()->url . $this->getClassSelector() . '/edit';

        }

        /**
         * Only administrators can change a static page.
         *
         * @param string $user_id the record id of the member to check; the signed-in member when empty
         * @return bool true when the member is an administrator
         */
        function canEdit($user_id = '')
        {
            if (empty($user_id)) {
                $user = \Idno\Core\Idno::site()->session()->currentUser();
            } else {
                $user = User::getByIdCached($user_id);
            }
            if (!($user instanceof User)) {
                return false;
            }
            if (!$user->isAdmin()) {
                return false;
            }

            return true;
        }

        /**
         * Reads the page from the request and publishes it.
         *
         * Returns true when it was saved. It returns false, with a message for the administrator, when the category is not
         * in the site's list (or "No Category"). Whatever was typed stays on the page, so the form is drawn again with it.
         *
         * @return bool true when the page was saved, false when it was not
         */
        function saveDataFromInput()
        {

            $body        = \Idno\Core\Idno::site()->currentPage()->getInput('body');
            $title       = \Idno\Core\Idno::site()->currentPage()->getInput('title');
            $category    = \Idno\Core\Idno::site()->currentPage()->getInput('category');
            $forward_url = \Idno\Core\Idno::site()->currentPage()->getInput('forward_url');
            $hide_title  = \Idno\Core\Idno::site()->currentPage()->getInput('hide_title');
            $access      = \Idno\Core\Idno::site()->currentPage()->getInput('access');

            // What was typed is kept in the page before the category is looked at, so that a form that cannot be saved is drawn again with it
            $this->title       = $title;
            $this->body        = $body;
            $this->category    = $category;
            $this->forward_url = $forward_url;
            $this->hide_title  = $hide_title;
            $this->setAccessFromRequest($access);

            if ($staticpages = \Idno\Core\Idno::site()->plugins()->get('StaticPages')) {
                /* @var IdnoPlugins\StaticPages\Main $staticpages */
                $categories = $staticpages->getCategories();
                if (in_array($category, $categories) || $category == 'No Category') {

                    if ($result = $this->publish()) {
                        return true;
                    }

                } else {
                    \Idno\Core\Idno::site()->session()->addMessage(\Idno\Core\Idno::site()->language()->_("Your selected category wasn't found in the list."));
                }
            }

            return false;

        }

        /**
         * A static page is not announced to other sites, so nothing is sent when it is deleted.
         */
        function deleteData()
        {
        }

    }

}
