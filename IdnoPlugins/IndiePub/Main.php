<?php

namespace IdnoPlugins\IndiePub {

    class Main extends \Idno\Common\Plugin
    {
        function registerTranslations()
        {
            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'indiepub', dirname(__FILE__) . '/languages/'
                )
            );
        }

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

        function getAdminIcon()
        {
            return 'send';
        }

    }

}

