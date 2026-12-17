<?php

namespace IdnoPlugins\Video {

    /**
     * Video: a post that shows a video from another service. The form and the delete are the site's own content pages, the settings page is a
     * controller in `Http/`, the rules are services in `Service/`.
     */
    class Main extends \Idno\Common\Plugin
    {
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/video/edit/?', ContentType::class);
            $routes->addContentEditRoute('/video/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/video/delete/:id/?', ContentType::class);

            // Administration: videos from PeerTube and Loops sites
            $routes->reserveForController('/admin/video/?');
            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'video/admin/menu');
        }

        function registerTranslations()
        {
            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'video', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'video';
        }
    }

}
