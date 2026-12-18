<?php

namespace IdnoPlugins\StaticPages {

    use Idno\Common\Plugin;

    /**
     * Adds static pages: standalone pages an administrator writes, such as "About" or "Contact", which are not part of the stream of posts.
     *
     * Pages are grouped into categories that an administrator adds, renames, deletes and orders, and the pages
     * in a category can be put in order by dragging. A page lives at `/pages/<slug>`. A page can forward to
     * another address, hide its title, and be made the site's home page in place of the stream.
     *
     * Only administrators can write and change static pages.
     */
    class Main extends Plugin
    {

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'staticpages', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Reserves the page, category and administration addresses for this plugin's controllers, and adds the plugin to the admin menu.
         */
        function registerPages()
        {

            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/edit/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/edit/([A-Za-z0-9\-]+)/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/delete/([A-Za-z0-9\-]+)/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/homepage/set/([A-Za-z0-9\-]+)/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/homepage/clear/([A-Za-z0-9\-]+)/?');

            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/add/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/edit/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/delete/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/reorder/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/reorder/page/?');

            \Idno\Core\Idno::site()->routes()->reserveForController('/pages/([^/.]+)/?');

            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'staticpages/admin/menu');
        }

        /**
         * A static page set as the home page replaces the stream at the site's root, through the home page's replacement event
         * (`homepage/replace`: see HomepageReplacement). The streams under `/content/` stay the stream.
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->events()->addListener('homepage/replace', function (\Idno\Core\Event $event) {
                $data = $event->data();
                if (empty($data['page']) || empty($data['renderer'])) {
                    return;
                }
                $response = (new HomepageReplacement($this))->respond($data['page'], $data['renderer']);
                if ($response !== null) {
                    $event->setResponse($response);
                }
            });
        }

        /**
         * Sets a static page as the homepage, overwriting the current setting if one is set.
         * @param $pageId
         * @return bool
         */
        function setAsHomepage($pageId)
        {

            if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                if (\Idno\Core\Idno::site()->session()->currentUser()->isAdmin()) {
                    $obj = \Idno\Common\Entity::getByID($pageId);
                    if (!empty($obj)) {
                        return $this->homepage()->set((string) $pageId);
                    }
                }
            }

            return false;

        }

        /**
         * Removes a previously set static page from acting as the homepage. This will re-enable Idno's default
         * behavior.
         * @return bool
         */
        function clearHomepage()
        {

            if (\Idno\Core\Idno::site()->session()->isLoggedIn()) {
                if (\Idno\Core\Idno::site()->session()->currentUser()->isAdmin()) {
                    return $this->homepage()->clear();
                }
            }

            return false;

        }

        /**
         * The id of the static page that is the home page, or false when none is.
         */
        function getCurrentHomepageId()
        {
            $id = $this->homepage()->currentId();

            return $id === '' ? false : $id;
        }

        /**
         * Retrieves categories for static pages. You must have categories before you can create a page.
         * @return array
         */
        function getCategories()
        {
            return $this->categories()->all();
        }

        /**
         * Given a category, retrieves all pages for that category.
         * @param $category
         * @return array
         */
        function getPagesByCategory($category)
        {
            return (new Service\StoredPages())->inCategory((string) $category);
        }

        private function homepage(): Service\Homepage
        {
            return new Service\Homepage(\Idno\Core\Idno::container()->get(\Idno\Config\SiteSettings::class));
        }

        private function categories(): Service\Categories
        {
            return new Service\Categories(\Idno\Core\Idno::container()->get(\Idno\Config\SiteSettings::class), new Service\StoredPages());
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         */
        function getAdminIcon()
        {
            return 'file';
        }

    }

}
