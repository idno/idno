<?php

namespace IdnoPlugins\Photo {

    class Main extends \Idno\Common\Plugin
    {

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'photo', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/photo/edit/?', ContentType::class);
            $routes->addContentEditRoute('/photo/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/photo/delete/:id/?', ContentType::class);
        }

        /**
         * Get the total file usage
         * @param bool $user
         * @return int
         */
        function getFileUsage($user = false)
        {

            $total = 0;

            if (!empty($user)) {
                $search = ['user' => $user];
            } else {
                $search = [];
            }

            if ($photos = Photo::get($search, [], 9999, 0)) {
                foreach ($photos as $photo) {
                    /* @var Photo $photo */
                    if ($photo instanceof Photo) {
                        if ($attachments = $photo->getAttachments()) {
                            foreach ($attachments as $attachment) {
                                $total += $attachment['length'];
                            }
                        }
                    }
                }
            }

            return $total;

        }

        function getAdminIcon()
        {
            return 'image';
        }

    }

}

