<?php

    /**
     * The webmention client Idno sends and discovers webmentions with.
     *
     * It is the IndieWeb library's client with its three HTTP calls (POST, HEAD, GET) replaced by
     * Webservice::safeSend(). The pages being mentioned and the endpoints they name are chosen by other
     * people, so every request goes through the remote client, which refuses addresses that point back
     * into your own network. Each call returns the array shape the library expects: `code`, `headers`,
     * and, as the call needs them, `body` and `url` (the address after redirects).
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /** The IndieWeb library's webmention client with its HTTP calls sent through the remote client, so they cannot reach your own network. */
    class MentionClient extends \IndieWeb\MentionClient
    {

        // The pages that are mentioned, and the endpoints they name, are chosen by other people,
        // so every request goes through Webservice::safeSend().

        /**
         * Sends a POST request to a webmention endpoint.
         *
         * @param string               $url     The address to post to.
         * @param string|array<mixed>  $body    The form fields or raw body to send.
         * @param array<int|string, string> $headers Extra request headers.
         *
         * @return array{code: int|string, headers: array<string, mixed>, body: string} The response status code, parsed headers and body.
         */
        protected static function _post($url, $body, $headers = array())
        {
            $response = Webservice::safeSend('post', $url, $body, $headers);
            return [
                'code'    => $response['response'],
                'headers' => self::_parse_headers(isset($response['header']) ? $response['header'] : ''),
                'body'    => $response['content'],
            ];
        }

        /**
         * Sends a HEAD request, which finds out where a page ends up after redirects.
         *
         * @param string               $url     The address to request.
         * @param array<int|string, string> $headers Extra request headers.
         *
         * @return array{code: int|string, headers: array<string, mixed>, url: string} The response status code, parsed headers and final address.
         */
        protected static function _head($url, $headers = array())
        {
            $response = Webservice::safeSend('head', $url, null, $headers);
            return [
                'code'    => $response['response'],
                'headers' => self::_parse_headers(isset($response['header']) ? $response['header'] : ''),
                'url'     => $response['effective_url']
            ];
        }

        /**
         * Fetches a page.
         *
         * @param string               $url     The address to request.
         * @param array<int|string, string> $headers Extra request headers.
         *
         * @return array{code: int|string, headers: array<string, mixed>, body: string, url: string} The response status code, parsed headers, body and final address.
         */
        protected static function _get($url, $headers = array())
        {
            $response = Webservice::safeSend('get', $url, null, $headers);
            return [
                'code'    => $response['response'],
                'headers' => self::_parse_headers(isset($response['header']) ? $response['header'] : ''),
                'body'    => $response['content'],
                'url'     => $response['effective_url']
            ];
        }

    }

}
