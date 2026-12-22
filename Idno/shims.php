<?php

/*
 * Stand-ins for PHP functions and interfaces that some servers do not have. Each is defined only when the
 * server does not already provide the real one, so on a normal PHP these do nothing.
 */

// The interface a session storage class implements, for a PHP built without it.
if (!interface_exists('SessionHandlerInterface')) {
    /**
     * The methods PHP calls on a custom session store.
     */
    interface SessionHandlerInterface
    {
        /**
         * Called when the session is closed.
         */
        public function close();

        /**
         * Called when a session is destroyed.
         */
        public function destroy($session_id);

        /**
         * Called now and then to delete sessions older than $maxlifetime seconds.
         */
        public function gc($maxlifetime);

        /**
         * Called when a session starts.
         */
        public function open($save_path, $name);

        /**
         * Called to load a session's saved data.
         */
        public function read($session_id);

        /**
         * Called to save a session's data.
         */
        public function write($session_id, $session_data);
    }
}

// A server without the XML-RPC extension gets a decoder that finds nothing.


if (!function_exists('xmlrpc_decode')) {

    /**
     * Stand-in for xmlrpc_decode(): ignores its argument and returns false (nothing decoded).
     *
     * @param  mixed $this_will_be_ignored
     * @return bool Always false
     */
    function xmlrpc_decode($this_will_be_ignored)
    {
        return false;
    }

}

    // Shim for missing pecl function from https://php.net/manual/en/function.http-parse-headers.php#112986
if (!function_exists('http_parse_headers')) {
    /**
     * Stand-in for the PECL function of the same name: parses a block of raw HTTP response headers into an array.
     *
     * A header sent more than once becomes an array of its values, and a folded continuation line is joined on to the
     * header above it. A status line (`HTTP/1.1 200 OK`) is stored under the key 0.
     *
     * @param  string $raw_headers The headers, one per line
     * @return array<int|string, string|array<int, string>>
     */
    function http_parse_headers($raw_headers)
    {
        $headers = array();
        $key     = '';

        foreach (explode("\n", $raw_headers) as $i => $h) {
            $h = explode(':', $h, 2);

            if (isset($h[1])) {
                if (!isset($headers[$h[0]])) {
                    $headers[$h[0]] = trim($h[1]);
                } elseif (is_array($headers[$h[0]])) {
                    $headers[$h[0]] = array_merge($headers[$h[0]], array(trim($h[1])));
                } else {
                    $headers[$h[0]] = array_merge(array($headers[$h[0]]), array(trim($h[1])));
                }

                $key = $h[0];
            } else {
                if (substr($h[0], 0, 1) == "\t") {
                    $headers[$key] .= "\r\n\t" . trim($h[0]);
                } elseif (!$key) {
                    $headers[0] = trim($h[0]);
                }
                trim($h[0]);
            }
        }

        return $headers;
    }
}

