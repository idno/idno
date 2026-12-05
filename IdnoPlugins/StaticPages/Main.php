<?php

namespace IdnoPlugins\StaticPages {

    use Idno\Common\Plugin;

    class Main extends Plugin
    {

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'staticpages', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function registerPages()
        {

            \Idno\Core\Idno::site()->routes()->addRoute('/staticpages?/edit/?', 'IdnoPlugins\StaticPages\Pages\Edit');
            \Idno\Core\Idno::site()->routes()->addRoute('/staticpages?/edit/([A-Za-z0-9\-]+)/?', '\IdnoPlugins\StaticPages\Pages\Edit');
            \Idno\Core\Idno::site()->routes()->addRoute('/staticpages?/delete/([A-Za-z0-9\-]+)/?', '\IdnoPlugins\StaticPages\Pages\Delete');
            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/homepage/set/([A-Za-z0-9\-]+)/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/staticpages?/homepage/clear/([A-Za-z0-9\-]+)/?');

            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/add/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/edit/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/delete/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/reorder/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/staticpages/reorder/page/?');

            \Idno\Core\Idno::site()->routes()->addRoute('/pages/([^/.]+)/?', 'IdnoPlugins\StaticPages\Pages\View');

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
         * Gets the ID of the page which is currently acting as the homepage, if any is set.
         * @return string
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

        function getAdminIcon()
        {
            return 'file';
        }

    }

}
