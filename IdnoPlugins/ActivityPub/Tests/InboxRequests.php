<?php

namespace IdnoPlugins\ActivityPub\Tests {

    use Symfony\Component\HttpFoundation\Request;

    /**
     * A request as an inbox receives it: the method and the address exactly as the sender used them, its headers and its body.
     */
    trait InboxRequests
    {

        /**
         * Builds the request an inbox receives, with the headers and the body exactly as the sender used them.
         *
         * @param string               $method  The method as sent
         * @param string               $uri     The request target as sent: path and query, below any subdirectory the site is in
         * @param array<string,string> $headers Header values by lower-case name
         * @param string               $body    The body as sent
         * @param array<string,mixed>  $server  More of the server's variables (SCRIPT_NAME for a site in a subdirectory)
         */
        private static function inboxRequest(string $method, string $uri, array $headers, string $body = '', array $server = []): Request
        {
            foreach ($headers as $name => $value) {
                $key = strtoupper(str_replace('-', '_', $name));
                $server[in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true) ? $key : 'HTTP_' . $key] = $value;
            }

            return Request::create($uri, $method, [], [], [], $server, $body);
        }
    }

}
