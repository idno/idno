<?php

namespace IdnoPlugins\Moderation {

    /**
     * Moderation: members report posts, comments and members; administrators work a queue, remove or restore content, ban or unban members and mail the
     * people involved. The pages are controllers in `Http/`, the rules are services in `Service/`, the records are the entities in `Entities/` (kept
     * from the moment they are saved to administrators only: `access` is `MODERATION`, which no member is ever matched against).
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
                    'moderation', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Reserves the report and admin addresses for this plugin's controllers, and adds report links to posts, comments and profiles, and the moderation queue to the admin menu.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->reserveForController('/moderation/report/?');
            $routes->reserveForController('/admin/moderation/?');
            $routes->reserveForController('/admin/moderation/settings/?');
            $routes->reserveForController('/admin/moderation/case/([A-Za-z0-9\-]+)/?');
            $routes->reserveForController('/admin/moderation/case/([A-Za-z0-9\-]+)/action/?');
            $routes->reserveForController('/admin/moderation/member/([A-Za-z0-9\-]+)/?');

            $template = \Idno\Core\Idno::site()->template();
            $template->extendTemplate('shell/head', 'moderation/shell/head');
            $template->extendTemplate('admin/menu/items', 'moderation/admin/menu');
            $template->extendTemplate('content/menu/items', 'moderation/menu/post');
            $template->extendTemplate('entity/annotations/menu/items', 'moderation/menu/comment');
            $template->extendTemplate('entity/User/menu/items', 'moderation/menu/profile');
            $template->extendTemplate('forms/components/usersearch/user/actions', 'moderation/admin/useraction');
        }

        /**
         * A mail that was put together when something happened is sent from the queue (`Service\Notices::send()`).
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->events()->addListener(Service\Notices::EVENT, function (\Idno\Core\Event $event) {
                $data = $event->data();
                if (!is_array($data)) {
                    return;
                }
                \Idno\Core\Idno::container()->get(Service\Notices::class)->send($data);
            });
            // A post that was announced and is taken down tells the pages it linked to, as a deletion does
            \Idno\Core\Idno::site()->events()->addListener('moderation/announce-removal', function (\Idno\Core\Event $event) {
                $entity = $event->data()['object'] ?? null;
                if ($entity instanceof \Idno\Common\Entity) {
                    \Idno\Core\Webmention::queueMentions($entity->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($entity->getTitle() . ' ' . $entity->getDescription()));
                }
            });
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         */
        function getAdminIcon()
        {
            return 'scroll-text';
        }
    }

}
