<?php

namespace IdnoPlugins\Media {

    /**
     * Adds audio and video uploads to a site: a post that is a sound or video file, with a title and a description.
     *
     * The file is stored through the site's file store and played back by the browser's own player.
     * The accepted extensions are mp4, mov, webm, ogg, mpeg, mp3, m4a, wav and vorbis.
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
                    'media', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Adds the routes to upload, edit and delete audio and video posts.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/media/edit/?', ContentType::class);
            $routes->addContentEditRoute('/media/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/media/delete/:id/?', ContentType::class);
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

            if ($media = Media::get($search, [], 9999, 0)) {
                foreach ($media as $post) {
                    /* @var Media $post */
                    if ($attachments = $post->getAttachments()) {
                        foreach ($attachments as $attachment) {
                            $total += $attachment['length'];
                        }
                    }
                }
            }

            return $total;
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The icon name, `film`
         */
        function getAdminIcon()
        {
            return 'film';
        }
    }
}

