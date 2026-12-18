<?php

namespace IdnoPlugins\IndiePub {

    /**
     * Lets apps sign in to a site and post to it, with IndieAuth and Micropub.
     *
     * IndieAuth lets a member sign in to another service with their own site's address, and gives apps a
     * token. Micropub lets an app that holds such a token create, edit and delete posts, and upload files.
     * The member's approvals and the tokens they gave out are listed in their account settings, where they
     * can add or revoke one. Every page the site draws also announces the three endpoints in `Link` headers
     * so apps can find them.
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
                    'indiepub', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * Reserves the IndieAuth and Micropub addresses and the member's account pages for this plugin's controllers, and adds the discovery links to the page head and the entry to the account menu.
         */
        function registerPages()
        {
            \Idno\Core\Idno::site()->routes()->reserveForController('/indieauth/auth/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/indieauth/approve/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/indieauth/token/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/micropub/endpoint/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/account/indiepub/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/account/indiepub/revoke/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/account/indiepub/add/?');

            \Idno\Core\Idno::site()->template()->extendTemplate('shell/head', 'indiepub/shell/head');
            \Idno\Core\Idno::site()->template()->extendTemplate('account/menu/items', 'account/menu/items/indiepub');
        }

        /**
         * Adds the `Link` headers that tell apps where the authorization, token and Micropub endpoints are, to every page the site draws, error pages and HEAD requests included.
         */
        function registerEventHooks()
        {
            // The discovery headers go out with every page the site draws, error pages and HEAD requests included, as the page begins
            // (a listener of page/head would miss the pages that are refused or not found before it)
            \Idno\Core\Idno::site()->events()->addListener(
                'page/ready', function (\Idno\Core\Event $event) {
                    if (headers_sent()) {
                        // Output has begun (a page built on the command line, as a test does): a header can no longer be added
                        return;
                    }
                    $url   = \Idno\Core\Idno::site()->config()->getURL();
                    $sent  = array_map('strtolower', headers_list());
                    $links = [
                        '<' . $url . 'indieauth/auth>; rel="authorization_endpoint"',
                        '<' . $url . 'indieauth/token>; rel="token_endpoint"',
                        '<' . $url . 'micropub/endpoint>; rel="micropub"',
                    ];
                    foreach ($links as $link) {
                        // A page that is built twice (a PATCH is) says page/ready twice: each line goes out once
                        if (!in_array(strtolower('Link: ' . $link), $sent, true)) {
                            header('Link: ' . $link, false);
                        }
                    }
                }
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         */
        function getAdminIcon()
        {
            return 'send';
        }

    }

}

