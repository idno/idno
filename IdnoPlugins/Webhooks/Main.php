<?php

namespace IdnoPlugins\Webhooks {

    use Idno\Common\Entity;
    use Idno\Common\Plugin;
    use Idno\Core\Webservice;

    /**
     * Posts a short message to web addresses you choose whenever a member publishes.
     *
     * An administrator lists the webhooks (an address and a title each) on the admin page. Each one then
     * shows up as a syndication account, so a member can tick it when they post. The message is a JSON
     * document with `text` (the title and the post's address), `title`, `content_type`, and the member's
     * `username` and `icon_url`, close to what chat tools take for an incoming webhook. Notes, articles,
     * bookmarks and events can be sent.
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
                    'webhooks', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Adds the plugin to the admin menu (its admin page is its controller's route).
         */
        function registerPages()
        {
            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'webhooks/admin/menu');

        }

        /**
         * Registers the `webhooks` syndication service and one account for each configured hook, and posts to a hook when a member publishes to it.
         *
         * A hook whose address is not a web address that can be posted to is skipped.
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->syndication()->registerService('webhooks', function() {
                return $this->hasWebhooks();
            }, array('note', 'bookmark', 'event', 'article'));

            if ($this->hasWebhooks()) {
                foreach (\Idno\Core\Idno::site()->config()->webhook_syndication as $hook) {
                    if (!empty($hook['url']) && \IdnoPlugins\Webhooks\Service\WebhookList::isPostable($hook['url']))
                        \Idno\Core\Idno::site()->syndication()->registerServiceAccount('webhooks', $hook['url'], $hook['title']);
                }
            }

            $hook_function = function(\Idno\Core\Event $event) {

                $eventdata = $event->data();
                if ($this->hasWebhooks()) {
                    $object = $eventdata['object'];
                    // A hook stored before only web addresses were kept is never posted to
                    if (!empty($object) && $object instanceof Entity && !empty($eventdata['syndication_account']) && \IdnoPlugins\Webhooks\Service\WebhookList::isPostable($eventdata['syndication_account'])) {

                        $payload = array();
                        $hook_url = $eventdata['syndication_account'];

                        if ($owner = $object->getOwner()) {
                            $payload['icon_url'] = $owner->getIcon();
                            $payload['username'] = $owner->getHandle();
                        }
                        $payload['content_type'] = $object->getActivityStreamsObjectType();
                        $payload['text'] = $object->getPublicTitle() . ' <' . $object->getURL() . '>';
                        $payload['title'] = $object->getPublicTitle();

                        // A hook the admin configured is the site's to call; any other URL (one that is
                        // no longer among them) goes through the client that refuses private networks.
                        $site_hooks = array_column((array) \Idno\Core\Idno::site()->config()->webhook_syndication, 'url');
                        if (in_array($hook_url, $site_hooks, true)) {
                            Webservice::post($hook_url, json_encode($payload), ['Content-Type: application/json']);
                        } else {
                            Webservice::safeSend('post', $hook_url, json_encode($payload), ['Content-Type: application/json']);
                        }

                    }
                }

            };

                \Idno\Core\Idno::site()->events()->addListener('post/note/webhooks', $hook_function);
                \Idno\Core\Idno::site()->events()->addListener('post/article/webhooks', $hook_function);
                \Idno\Core\Idno::site()->events()->addListener('post/bookmark/webhooks', $hook_function);
                \Idno\Core\Idno::site()->events()->addListener('post/event/webhooks', $hook_function);

        }

        /**
         * Have webhooks been registered in the system?
         *
         * @return bool True when the `webhook_syndication` setting has a value; false when there are none
         */
        function hasWebhooks()
        {
            return !empty(\Idno\Core\Idno::site()->config()->webhook_syndication);
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The Lucide icon name
         */
        function getAdminIcon()
        {
            return 'webhook';
        }

    }

}

