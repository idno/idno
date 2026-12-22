<?php

namespace IdnoPlugins\LegacyPages {

    /**
     * Legacy pages: serves the `Idno\Common\Page` classes that plugins written for Idno 1.x register with `addRoute()` and `hijackRoute()`, with the old
     * router (Toro), as 1.x did. Off by default. While it is on, `Service/LegacyPageRouting` hands such a request to `Http/LegacyController`, whose
     * response runs the page while it is sent (`Router/`). It registers no address of its own: the route table is the site's.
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
                    'legacypages', dirname(__FILE__) . '/languages/'
                )
            );
        }
    }

}
