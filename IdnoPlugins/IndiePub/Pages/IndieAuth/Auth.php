<?php

namespace IdnoPlugins\IndiePub\Pages\IndieAuth {

    use Idno\Entities\User;
    use Idno\Core;

    class Auth extends \Idno\Common\Page
    {
        function __construct()
        {
            parent::__construct();
            header('IndieAuth: authorization_endpoint');
        }

        // GET requests show the login page
        function getContent()
        {
            $headers      = self::getallheaders();
            $me           = $this->getInput('me');
            $client_id    = $this->getInput('client_id');
            $redirect_uri = $this->getInput('redirect_uri');
            $state        = $this->getInput('state');
            $scope        = $this->getInput('scope');
            $code_challenge        = $this->getInput('code_challenge');
            $code_challenge_method = $this->getInput('code_challenge_method');

            if (empty($me)) {
                 $this->setResponse(403);
                 echo "\"me\" parameter must be provided.";
                 exit;
            }
            // not logged in? they'll need to enter their password
            if (!($user = \Idno\Core\site()->session()->currentUser())) {
                // Do login and redirect workflow
                $this->forwardToLogin($this->currentUrl());
                exit;
            }

            // The same rule as the approval itself: the member's own address, or the site's
            if (!self::isAddressOfMember($me, $user)) {
                $this->setResponse(403);
                echo '"' . htmlspecialchars((string) $me, ENT_QUOTES, 'UTF-8') . '" does not match the logged in user "'
                    . htmlspecialchars((string) $user->getIndieAuthURL(), ENT_QUOTES, 'UTF-8') . '".';
                exit;
            }

            if ($problem = self::clientError($client_id, $redirect_uri)) {
                $this->setResponse(400);
                echo $problem;
                exit;
            }

            if ($problem = self::challengeError($code_challenge, $code_challenge_method)) {
                $this->setResponse(400);
                echo $problem;
                exit;
            }

            $me_prime = $user->getIndieAuthURL();
            $t        = \Idno\Core\site()->template();
            $t->body  = $t->__(array(
                'me'           => $me_prime,
                'client_id'    => $client_id,
                'pretty_id'    => preg_replace('/^https?:\/\//', '', $client_id),
                'scope'        => $scope,
                'redirect_uri' => $redirect_uri,
                'state'        => $state,
                'code_challenge'        => $code_challenge,
                'code_challenge_method' => $code_challenge_method,
            ))->draw('indiepub/auth');
             $t->title = empty($scope) ? 'Authenticate' : 'Authorize';
             return $t->drawPage();
        }

        // note post instead of postContent to skip the CSRF token validation
        function post()
        {
            $code         = $this->getInput('code');
            $client_id    = $this->getInput('client_id');
            $redirect_uri = $this->getInput('redirect_uri');

            $headers      = self::getallheaders();

            $verified = Auth::verifyCode($code, $client_id, $redirect_uri, $this->getInput('code_verifier'));
            if ($verified['valid']) {
                $this->setResponse(200);
                header('Content-Type: application/json');
                echo json_encode(array(
                    'scope'        => $verified['scope'],
                    'me'           => $verified['me'],
                ));
                exit;
            }

            $this->setResponse(400);
            header('Content-Type: application/json');
            echo json_encode(array(
                'error' => $verified['reason'] ? $verified['reason'] : 'Invalid auth code',
            ));
        }

        /**
         * How long an authorization code can be redeemed for, in seconds. The IndieAuth
         * specification allows ten minutes at most.
         */
        const CODE_LIFETIME = 600;

        /**
         * A new authorization code or access token: 256 bits from the system's random
         * source, as 64 hexadecimal characters.
         *
         * @return string
         */
        static function generateSecret()
        {
            return bin2hex(random_bytes(32));
        }

        /**
         * Find the key of $secrets that equals $candidate, comparing in constant time.
         * Tokens and codes are the keys of the arrays they are stored in.
         *
         * @param  mixed $secrets   the stored array, keyed by code or token
         * @param  mixed $candidate the value sent by the client
         * @return string|int|null the matching key, or null
         */
        static function matchingKey($secrets, $candidate)
        {
            if (!is_array($secrets) || !is_string($candidate) || $candidate === '') {
                return null;
            }
            $match = null;
            foreach ($secrets as $key => $data) {
                // PHP turns an all-digit key into an integer, hence the cast
                if (hash_equals((string) $key, $candidate)) {
                    $match = $key;
                }
            }

            return $match;
        }

        /**
         * Whether an address is a plain http or https address: a scheme, a host, and
         * nothing that programs are known to read differently. An address with a backslash,
         * whitespace or a control character, with a user or password part, or with a
         * fragment is refused, because a browser and PHP can disagree about which host
         * such an address names.
         */
        private static function isWebAddress($address)
        {
            if (!is_string($address) || preg_match('/[\x00-\x20\x7f\\\\#]/', $address)) {
                return false;
            }
            $parts = parse_url($address);
            if (!is_array($parts) || empty($parts['host'])) {
                return false;
            }
            $scheme = strtolower($parts['scheme'] ?? '');
            if ($scheme !== 'http' && $scheme !== 'https') {
                return false;
            }
            // No user or password part: neither as PHP reads the address, nor an @ anywhere
            // before the path begins
            if (isset($parts['user']) || isset($parts['pass'])) {
                return false;
            }
            $authority = substr($address, strpos($address, '://') + 3);
            $authority = substr($authority, 0, strcspn($authority, '/?'));

            return strpos($authority, '@') === false;
        }

        /**
         * The scheme, host and port an address is served from, as "scheme://host:port". An
         * address with no port has its scheme's own: 80 for http, 443 for https.
         */
        private static function origin($address)
        {
            $parts = parse_url($address);
            $scheme = strtolower($parts['scheme']);

            return $scheme . '://' . strtolower($parts['host']) . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        }

        /**
         * Check the client of an authorization request. A code is sent to the redirect_uri,
         * so both it and the client_id must be given, be plain http or https addresses, and
         * have the same scheme, host and port (https://indieauth.spec.indieweb.org/#redirect-url).
         *
         * @param  mixed $client_id    the client_id parameter
         * @param  mixed $redirect_uri the redirect_uri parameter
         * @return string|null what is wrong, or null
         */
        static function clientError($client_id, $redirect_uri)
        {
            if (!self::isWebAddress($client_id)) {
                return 'client_id must be an http or https address.';
            }
            if (!self::isWebAddress($redirect_uri)) {
                return 'redirect_uri must be an http or https address.';
            }
            if (self::origin($redirect_uri) !== self::origin($client_id)) {
                return 'redirect_uri must be on the same domain as client_id.';
            }

            return null;
        }

        /**
         * An address in the form two addresses are compared in: host in lower case, the
         * port when one is given, and the path without a slash at its end. The scheme is
         * left out, because a site can be reached over both http and https.
         *
         * @return string|null null for anything that is not an http or https address
         */
        private static function comparableAddress($address)
        {
            if (!self::isWebAddress($address)) {
                return null;
            }
            $parts = parse_url($address);
            $comparable = strtolower($parts['host']);
            if (!empty($parts['port'])) {
                $comparable .= ':' . $parts['port'];
            }
            $comparable .= rtrim($parts['path'] ?? '', '/');
            if (isset($parts['query'])) {
                $comparable .= '?' . $parts['query'];
            }

            return $comparable;
        }

        /**
         * Whether the "me" of an approval is one the signed-in member may approve: their
         * own address, or the address of the site, which is what a client sends when the
         * member typed the site's name. No "me" at all is fine too. In every case the code
         * is issued for the member's own address, so this only refuses a "me" that names
         * somebody else.
         *
         * @param  mixed               $me   the me parameter
         * @param  \Idno\Entities\User $user the signed-in member
         * @return bool
         */
        static function isAddressOfMember($me, $user)
        {
            if ($me === null || $me === '') {
                return true;
            }
            $given = self::comparableAddress($me);
            if ($given === null) {
                return false;
            }

            return $given === self::comparableAddress($user->getIndieAuthURL())
                || $given === self::comparableAddress(\Idno\Core\Idno::site()->config()->getDisplayURL());
        }

        /**
         * Compare two request values as strings, in constant time.
         */
        private static function sameString($known, $given)
        {
            if (!is_scalar($known) && $known !== null) {
                return false;
            }
            if (!is_scalar($given) && $given !== null) {
                return false;
            }

            return hash_equals((string) $known, (string) $given);
        }

        /**
         * Check the PKCE parameters of an authorization request (RFC 7636). PKCE is optional,
         * so no challenge and no method is fine. When a challenge is sent, the method must be
         * S256 and the challenge the base64url form of a SHA-256 hash: 43 characters. The
         * "plain" method is not accepted, because it protects nothing.
         *
         * @param  mixed $challenge the code_challenge parameter
         * @param  mixed $method    the code_challenge_method parameter
         * @return string|null what is wrong, or null
         */
        static function challengeError($challenge, $method)
        {
            $noChallenge = $challenge === null || $challenge === '';
            $noMethod = $method === null || $method === '';
            if ($noChallenge && $noMethod) {
                return null;
            }
            if ($method !== 'S256') {
                return 'code_challenge_method must be S256.';
            }
            if (!is_string($challenge) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
                return 'code_challenge is not a valid S256 challenge.';
            }

            return null;
        }

        /**
         * Whether a code_verifier is the one a code's challenge was made from.
         */
        private static function verifierMatchesChallenge($verifier, $challenge)
        {
            if (!is_string($verifier) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)) {
                return false;
            }
            $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            return is_string($challenge) && hash_equals($challenge, $expected);
        }

        /**
         * Whether a stored code is past its lifetime. A code with no issue time counts as expired.
         */
        private static function codeHasExpired($data)
        {
            if (!is_array($data) || empty($data['issued_at'])) {
                return true;
            }

            return (time() - (int) $data['issued_at']) > self::CODE_LIFETIME;
        }

        /**
         * Issue an authorization code to a user who has approved a client, and drop
         * that user's expired codes.
         *
         * @param  \Idno\Entities\User $user
         * @param  array               $data me, redirect_uri, scope, state, client_id, and code_challenge
         *                                   with code_challenge_method when the client uses PKCE
         * @return string the code
         */
        static function issueCode($user, array $data)
        {
            $indieauth_codes = $user->indieauth_codes;
            if (empty($indieauth_codes) || !is_array($indieauth_codes)) {
                $indieauth_codes = array();
            }
            foreach ($indieauth_codes as $old => $details) {
                if (self::codeHasExpired($details)) {
                    unset($indieauth_codes[$old]);
                }
            }

            $code = self::generateSecret();
            $data['issued_at'] = time();
            $indieauth_codes[$code] = $data;
            $user->indieauth_codes = $indieauth_codes;
            $user->save(true);

            return $code;
        }

        static function findUserForCode($code)
        {
            if (!is_string($code) || $code === '') {
                return array();
            }
            // TODO encode user id in the auth code? or otherwise do a reverse lookup
            // to avoid checking every user
            for ($offset = 0 ; ; $offset += 10) {
                $users = \Idno\Entities\User::get(array(), array(), 10, $offset);
                if (empty($users)) {
                    break;
                }
                foreach ($users as $user) {
                    $indieauth_codes = $user->indieauth_codes;
                    $key = self::matchingKey($indieauth_codes, $code);
                    if ($key !== null) {
                        return array(
                            'user' => $user,
                            'data' => $indieauth_codes[$key],
                        );
                    }
                }
            }
            return array();
        }

        static function removeUsedAndExpiredCodes($user, $code)
        {
            $indieauth_codes = $user->indieauth_codes;
            if (!empty($indieauth_codes) && is_array($indieauth_codes)) {
                $used = self::matchingKey($indieauth_codes, $code);
                if ($used !== null) {
                    unset($indieauth_codes[$used]);
                }
                foreach ($indieauth_codes as $other => $data) {
                    if (self::codeHasExpired($data)) {
                        unset($indieauth_codes[$other]);
                    }
                }
                $user->indieauth_codes = $indieauth_codes;
                $user->save(true);
            }
        }

        // verify the code from login; note that this is called from the micropub client, so the session won't have any user data
        // $code_verifier is the PKCE verifier, for a code that was issued with a code_challenge
        static function verifyCode($code, $client_id, $redirect_uri, $code_verifier = null)
        {
            $found = Auth::findUserForCode($code);
            if (empty($found)) {
                return array(
                    'valid'  => false,
                    'reason' => 'unrecognized code.',
                );
            }

            $user = $found['user'];
            $data = $found['data'];

            // codes can only be used once: this one is spent whether or not the rest of the request is right
            Auth::removeUsedAndExpiredCodes($user, $code);

            if (self::codeHasExpired($data)) {

                \Idno\Core\Idno::site()->logging()->error("Auth code has expired");

                return array(
                    'valid'  => false,
                    'reason' => 'authentication code has expired',
                );
            }
            if (!self::sameString($data['redirect_uri'] ?? '', $redirect_uri)) {

                \Idno\Core\Idno::site()->logging()->error("Redirect url does not match the one the auth code was issued for");

                return array(
                    'valid'  => false,
                    'reason' => 'redirect_uri does not match',
                );
            }
            if (!self::sameString($data['client_id'] ?? '', $client_id)) {

                \Idno\Core\Idno::site()->logging()->error("Client ID does not match the one the auth code was issued for");

                return array(
                    'valid'  => false,
                    'reason' => 'client_id does not match',
                );
            }

            $challenge = $data['code_challenge'] ?? '';
            if (!empty($challenge)) {
                if (!self::verifierMatchesChallenge($code_verifier, $challenge)) {

                    \Idno\Core\Idno::site()->logging()->error("Code verifier does not match the challenge the auth code was issued with");

                    return array(
                        'valid'  => false,
                        'reason' => 'code_verifier does not match',
                    );
                }
            } else if ($code_verifier !== null && $code_verifier !== '') {

                // Nothing to check it against: the authorization request did not carry the challenge it should have
                \Idno\Core\Idno::site()->logging()->error("Code verifier sent for an auth code that was issued without a challenge");

                return array(
                    'valid'  => false,
                    'reason' => 'code_verifier sent, but the code was issued without a code_challenge',
                );
            }

            return array(
                'valid'  => true,
                'user'   => $user,
                // the identity a code stands for is its owner's, not a value stored with it
                'me'     => $user->getIndieAuthURL(),
                'scope'  => $data['scope'] ?? '',
            );
        }
    }
}
