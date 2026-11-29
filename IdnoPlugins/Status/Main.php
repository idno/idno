<?php

namespace IdnoPlugins\Status {

    class Main extends \Idno\Common\Plugin
    {

        function registerPages()
        {
            // The site's own form and delete serve a status update (a stored reply too, at the addresses it always had)
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentRoute('/status/edit/?', \Idno\Legacy\Placeholder\ContentEdit::class, ContentType::class);
            $routes->addContentRoute('/status/edit/:id/?', \Idno\Legacy\Placeholder\ContentEdit::class, ContentType::class);
            $routes->addContentRoute('/reply/edit/?', \Idno\Legacy\Placeholder\ContentEdit::class, ContentType::class);
            $routes->addContentRoute('/reply/edit/:id/?', \Idno\Legacy\Placeholder\ContentEdit::class, ContentType::class);
            $routes->addContentRoute('/status/delete/:id/?', \Idno\Legacy\Placeholder\ContentDelete::class, ContentType::class);
            $routes->addContentRoute('/reply/delete/:id/?', \Idno\Legacy\Placeholder\ContentDelete::class, ContentType::class);
        }

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'status', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'message-square';
        }

    }

}
