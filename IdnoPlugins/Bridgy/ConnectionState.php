<?php

namespace IdnoPlugins\Bridgy {

    /**
     * The one-use `state` that ties a Bridgy callback to the member's own account page.
     *
     * Bridgy sends the member's browser back to a GET address, so a session cookie alone proves nothing: a browser sends it on a top-level
     * link or redirect from any site. The account page makes a random value for each service, keeps it in the member's session and puts
     * it in the callback address it gives Bridgy; a callback changes the member's Bridgy status only when it brings the value back.
     * (The session's form token is not used: it would be handed to Bridgy.)
     */
    final class ConnectionState
    {
        const SESSION_KEY = 'bridgy_state';
        const MAX_LENGTH = 500;

        /**
         * Makes (and remembers in the session) the state for a service of the account page.
         */
        public static function issue(string $service): string
        {
            $state = bin2hex(random_bytes(16));
            $_SESSION[self::SESSION_KEY][$service] = $state;

            return $state;
        }

        /**
         * True once for the state the account page issued for the service; a state that is missing, wrong or already used is false, and a
         * wrong one leaves the real one alone.
         */
        public static function spend(string $service, string $given): bool
        {
            $expected = $_SESSION[self::SESSION_KEY][$service] ?? null;
            if (!is_string($expected) || $given === '' || !hash_equals($expected, $given)) {
                return false;
            }
            unset($_SESSION[self::SESSION_KEY][$service]);

            return true;
        }

        /**
         * Records the status a callback reports for the member, or says why not.
         *
         * @param  string $status  'enabled' or 'disabled'
         * @param  string $account the member's Bridgy page, as Bridgy sent it; for 'enabled' it must be an http(s) address
         * @return string|null     the error message to show the member, or null when the status was recorded
         */
        public static function record($user, string $service, string $state, string $status, string $account, string $key): ?string
        {
            $language = \Idno\Core\Idno::site()->language();
            if (!$user || !in_array($service, Pages\Account::$SERVICES, true) || !self::spend($service, $state)) {
                return $language->_("We couldn't check that this came from your account page, so nothing was changed. Please start again from here.");
            }

            $kept = isset($user->bridgy[$service]) && is_array($user->bridgy[$service]) ? $user->bridgy[$service] : [];
            $account = trim($account);
            if ($account !== '' || $status === 'enabled') {
                if (strlen($account) > self::MAX_LENGTH || \Idno\Core\UrlValidator::httpUrl($account) === '') {
                    return $language->_("Bridgy's answer didn't include a usable account address, so nothing was changed.");
                }
            } else {
                $account = (string) ($kept['user'] ?? '');
                $key = (string) ($kept['key'] ?? '');
            }
            if (strlen($key) > self::MAX_LENGTH) {
                return $language->_("Bridgy's answer was not what we expected, so nothing was changed.");
            }

            $bridgy = isset($user->bridgy) && is_array($user->bridgy) ? $user->bridgy : [];
            $bridgy[$service] = ['status' => $status, 'user' => $account, 'key' => $key];
            $user->bridgy = $bridgy;
            $user->save();

            return null;
        }
    }

}
