<?php

namespace IdnoPlugins\Portfolios {

    /**
     * Portfolios: members collect their own posts into named, ordered lists and show them from their profile. The pages are controllers in `Http/`, the
     * lookups are in `Service/`, the record is `Portfolio`.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {
            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'portfolios', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Adds "Add to portfolio" to the menu of a member's own posts. The portfolio pages (under a member's profile, and the edit, delete, items and picker pages) are its controllers' routes.
         */
        function registerPages()
        {
            $template = \Idno\Core\Idno::site()->template();
            // "Add to portfolio" in the "More" menu of a member's own posts
            $template->extendTemplate('content/menu/items', 'portfolios/menuitem');
            // "Portfolios" in the side navigation
            $template->extendTemplate('shell/nav/items', 'portfolios/nav');
            // The "Portfolios" button of a profile
            $template->extendTemplate('entity/User/profile/actions', 'portfolios/profilebutton');
            // The plugin's own stylesheet and script
            $template->extendTemplate('shell/head', 'portfolios/assets');
        }

        /**
         * Takes a post out of every portfolio it was in when it is deleted.
         */
        function registerEventHooks()
        {
            // A post that is deleted leaves every portfolio it was in
            \Idno\Core\Idno::site()->events()->addListener('deleted', function (\Idno\Core\Event $event) {
                \Idno\Core\Idno::container()->get(Service\Removal::class)->deleted($event);
            });
        }
    }

}
