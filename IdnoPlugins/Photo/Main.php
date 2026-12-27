<?php

namespace IdnoPlugins\Photo {

    /**
     * Adds photo posts to a site: one or more pictures with a title, a description and alt text for each picture.
     *
     * Uploads are checked (they must be images the site can show, with no script inside), and smaller
     * thumbnails are made for each. Other plugins can change the thumbnail sizes by listening to the
     * `photo/thumbnail/getsizes` event.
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
                    'photo', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Adds the routes to upload, edit and delete photo posts.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/photo/edit/?', ContentType::class);
            $routes->addContentEditRoute('/photo/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/photo/delete/:id/?', ContentType::class);
        }

        /**
         * Get the total file usage
         * @param string|bool $user A member's record id to count only that member's files, or false for everyone
         * @return int The bytes of stored files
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

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The icon's name
         */
        function getAdminIcon()
        {
            return 'image';
        }

    }

}

