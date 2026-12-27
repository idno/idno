<?php

namespace Idno\Core {

    use Idno\Common\Component;

    /**
     * Makes random tokens (for sessions, API keys, form tokens and the like) from the operating
     * system's cryptographic random source.
     */
    class TokenProvider extends Component
    {

        /**
         * Generate a cryptographically secure random token, returning it as a HEX encoded string.
         * Note: Hex is two chars per byte, so $length = 16 would produce a 32 char string (same length as md5(rand()), but more secure)
         *
         * @param  int $length Length in bytes
         * @return string The token, as hex characters
         * @throws \Idno\Exceptions\ConfigurationException If the random source is not strong enough.
         */
        function generateHexToken($length)
        {
            return bin2hex($this->generateToken($length));
        }

        /**
         * Generate a cryptographically secure random token.
         *
         * @param  int $length Length in bytes
         * @return string Raw bytes, not printable. Use generateHexToken() for text.
         * @throws \Idno\Exceptions\ConfigurationException If the random source is not strong enough, which
         *                                                  usually means a broken or very old OpenSSL.
         */
        function generateToken($length)
        {
            $strength = true;
            $bytes    = openssl_random_pseudo_bytes($length, $strength);

            if (!$strength) {
                throw new \Idno\Exceptions\ConfigurationException(\Idno\Core\Idno::site()->language()->_("Token was generated using an a cryptographically weak algorithm, this probably means your version of OpenSSL is broken or very old."));
            }

            return $bytes;
        }

        /**
         * Helper that will return a partially redacted token for output, such as in a log line.
         * It keeps the first three and last five characters (`abc[...]vwxyz`), enough to tell
         * two tokens apart without revealing either.
         *
         * @param  string $token The token to redact
         * @return string The redacted token
         */
        public static function truncateToken($token)
        {
            return substr($token, 0, 3) . '[...]' . substr($token, -5);
        }

    }

}

