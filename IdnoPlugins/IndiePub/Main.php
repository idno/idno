<?php

namespace IdnoPlugins\IndiePub {

    use IdnoPlugins\IndiePub\Pages\IndieAuth\Token;

    class Main extends \Idno\Common\Plugin
    {
        /// The scopes that mean something to the Micropub endpoint. "post" is what "create" was
        /// called before, and "draft" is asked for by clients that only save drafts.
        const MICROPUB_SCOPES = ['create', 'post', 'update', 'delete', 'media', 'draft'];

        /// What is stored with the IndieAuth access token that authenticated this request
        /// (an array), or null when no such token did
        private static $tokenData = null;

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
            \Idno\Core\Idno::site()->routes()->addRoute('/indieauth/auth/?', '\IdnoPlugins\IndiePub\Pages\IndieAuth\Auth', true);
            \Idno\Core\Idno::site()->routes()->addRoute('/indieauth/approve/?', '\IdnoPlugins\IndiePub\Pages\IndieAuth\Approve', true);
            \Idno\Core\Idno::site()->routes()->addRoute('/indieauth/token/?', '\IdnoPlugins\IndiePub\Pages\IndieAuth\Token', true);
            \Idno\Core\Idno::site()->routes()->addRoute('/micropub/endpoint/?', '\IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint', true);
            \Idno\Core\Idno::site()->routes()->addRoute('/account/indiepub/?', '\IdnoPlugins\IndiePub\Pages\Account');
            \Idno\Core\Idno::site()->routes()->addRoute('/account/indiepub/revoke/?', '\IdnoPlugins\IndiePub\Pages\Revoke');
            \Idno\Core\Idno::site()->routes()->addRoute('/account/indiepub/add/?', '\IdnoPlugins\IndiePub\Pages\Add');

            \Idno\Core\Idno::site()->template()->extendTemplate('shell/head', 'indiepub/shell/head');
            \Idno\Core\Idno::site()->template()->extendTemplate('account/menu/items', 'account/menu/items/indiepub');

            header('Link: <' . \Idno\Core\Idno::site()->config()->getURL() . 'indieauth/auth>; rel="authorization_endpoint"', false);
            header('Link: <' . \Idno\Core\Idno::site()->config()->getURL() . 'indieauth/token>; rel="token_endpoint"', false);
            header('Link: <' . \Idno\Core\Idno::site()->config()->getURL() . 'micropub/endpoint>; rel="micropub"', false);
        }

        /**
         * Authenticate the current request by the access token it carries, if it carries one:
         * an IndieAuth access token of a user, or the API key of the site's first
         * administrator. The token is taken from the Authorization header (Bearer), or else
         * from the access_token field.
         *
         * On success the token's user becomes the user of this request, and the request is
         * marked as an API request, which means that no form token is asked of it and that
         * the session is destroyed when it ends.
         *
         * Call this only from the page a token is meant for (the Micropub endpoint). It is
         * deliberately not called for every request: a token given to a Micropub client must
         * not let that client use the rest of the site as the user.
         *
         * @return \Idno\Entities\User|false user on success
         */
        public static function authenticate()
        {
            self::$tokenData = null;

            $headers = \Idno\Common\Page::getallheaders();
            if (!empty($headers['Authorization'])) {
                $token = $headers['Authorization'];
                $token = trim(str_replace('Bearer', '', $token));
            } else {
                $token = trim((string) \Idno\Core\Input::getInput('access_token'));
            }

            if (!empty($token)) {

                $found = Token::findUserForToken($token);
                if (!empty($found)) {
                    \Idno\Core\Idno::site()->session()->setIsAPIRequest(true);
                    $user = $found['user'];
                    \Idno\Core\Idno::site()->session()->refreshSessionUser($user);
                    // The request is held to the scope of this token
                    self::$tokenData = (array) $found['data'];

                    return $user;
                }
                $user = \Idno\Entities\User::getOne(array('admin' => true));
                if ($user && hash_equals((string) $user->getAPIkey(), $token)) {
                    \Idno\Core\Idno::site()->session()->setIsAPIRequest(true);
                    \Idno\Core\Idno::site()->session()->refreshSessionUser($user);

                    return $user;
                }
            }

            return false;
        }

        /**
         * The scopes the member approved for the IndieAuth access token that authenticated
         * this request.
         *
         * Null means that the request is not held to a scope: it was not authenticated by an
         * IndieAuth access token (a signed API request, the administrator's API key), or its
         * token was stored with no scope, as versions did that issued a token for a sign-in
         * without one. Such a token does what every token did before the scope was checked.
         * A token that has a scope is held to it.
         *
         * @return string[]|null
         */
        public static function tokenScopes()
        {
            if (self::$tokenData === null) {
                return null;
            }

            return self::parseScope(self::$tokenData['scope'] ?? null);
        }

        /**
         * The scopes in a stored scope value: a text of names separated by spaces (or commas,
         * as some early clients sent them).
         *
         * @param  mixed $scope
         * @return string[]|null null for a value that records no scope (missing or empty);
         *                       an empty list for anything that is no text
         */
        public static function parseScope($scope)
        {
            if ($scope === null || $scope === false) {
                return null;
            }
            if (is_array($scope)) {
                $scope = implode(' ', array_filter($scope, 'is_string'));
            } else if (!is_string($scope)) {
                return array();
            } else if (trim($scope) === '') {
                return null;
            }

            return array_values(array_unique(preg_split('/[\s,]+/', $scope, -1, PREG_SPLIT_NO_EMPTY)));
        }

        /**
         * May this request do something that needs one of the given scopes?
         *
         * @param  string[] $anyOf scopes of which one is enough
         * @return bool true for a request that is not held to a scope (see tokenScopes())
         */
        public static function tokenAllows(array $anyOf)
        {
            $scopes = self::tokenScopes();

            return $scopes === null || !empty(array_intersect($anyOf, $scopes));
        }

        function getAdminIcon()
        {
            return 'send';
        }

    }

}

