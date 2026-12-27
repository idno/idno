<?php

/**
 * Bonita form handling class: the form token that proves a posted form came from the visitor's own session.
 *
 * @package    Bonita
 * @subpackage Forms
 */

namespace Idno\Core\Bonita {

    /**
     * Static helpers for the form token (`__bTk`) a form prints and a handler checks. A legacy page checks it with
     * `validateToken()`; a controller declares `#[IsCsrfTokenValid]` and does not call this class.
     */
    class Forms extends Templates
    {

        /**
         *  Gatekeeper function that validates input forms and prevents csrf attacks.
         *  Call this from your form action code.
         *
         *  The token is the session's own (`Idno\Security\FormToken`), posted as `__bTk`. The time (`__bTs`) and
         *  the action (`__bTa`) a form prints are ignored, and so is $action: a token is good for as long as the
         *  session is. A token that is missing, is not a string or is not the session's is simply invalid. A
         *  stateless (API) request carries no form token and is always valid.
         *
         * @param  string  $action                    Unused; kept for the signature.
         * @param  boolean $haltExecutionOnBadRequest If set to true, the function halts all execution if the form doesn't validate. (True by default.)
         * @return true|false false when the token is invalid and the request is not halted; with the default, the script exits instead of returning false
         */
        public static function validateToken($action = '', $haltExecutionOnBadRequest = true)
        {
            if (\Idno\Core\Idno::site()->session()->isAPIRequest()) {
                return true;
            }

            if (self::formToken()->isValid($_REQUEST[\Idno\Security\FormToken::FIELD] ?? null)) {
                return true;
            }
            if ($haltExecutionOnBadRequest) {
                exit;
            }

            return false;
        }

        /**
         *  Determines whether the request carries the token fields a form submission has (`__bTk` and `__bTs`). It does not
         *  check that the token is valid: call `validateToken()` for that.
         *
         * @return true|false True when both fields are present, false when either is missing
         */
        public static function formSubmitted()
        {

            if (isset($_REQUEST['__bTk']) && isset($_REQUEST['__bTs'])) {
                return true;
            }

            return false;
        }

        /**
         *    The session's form token: 64 lower-case hex characters, the same for every form of the session. The
         *    action and the time are ignored (they are printed with the token for the forms that always carried
         *    them).
         *
         * @param string     $action Ignored.
         * @param int|string $time   Ignored.
         * @return string The token: 64 lower-case hexadecimal characters
         */
        public static function token($action, $time)
        {
            return self::formToken()->value();
        }

        /**
         *  Forgets the session's form token, so that the next form is drawn with a new one. Called when the session's
         *  id changes (logging in) and nowhere else.
         */
        public static function forgetToken()
        {
            self::formToken()->forget();
        }

        /**
         * The session's form token service.
         *
         * @return \Idno\Security\FormToken The service that holds the session's token
         */
        private static function formToken(): \Idno\Security\FormToken
        {
            return \Idno\Core\Idno::container()->get(\Idno\Security\FormToken::class);
        }

        /**
         * Obfuscate a form field name: a hash of the field name with the site secret, the same for the same name on every
         * request, so a form's field names are not guessable by another site.
         *
         * @param  string $field The form field's name
         * @return string 32 hexadecimal characters
         */
        public static function obfuscateField($field)
        {
            return md5(\Idno\Core\Idno::site()->config()->site_secret . $field);
        }

    }

}
