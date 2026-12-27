<?php


namespace Idno\Core\Templating {

    use Idno\Core\{ Idno, Webservice };

    /**
     * Helpers for reading and rewriting the address of the current page. Used by `DefaultTemplate`; templates reach them as
     * `$this->getCurrentURL()` and so on.
     */
    trait Urls
    {


        /**
         * Returns a version of the current page URL with the specified variable removed from the address line. Other
         * variables stay.
         *
         * @param  string $variable_name Name of the query variable to remove
         * @return string The current page's address without that variable
         */
        function getCurrentURLWithoutVar($variable_name)
        {
            $components = parse_url($this->getCurrentURL());
            if (!empty($components['query'])) {
                parse_str($components['query'], $url_var_array);
                if (!empty($url_var_array[$variable_name])) {
                    unset($url_var_array[$variable_name]);
                }
            } else {
                $url_var_array = [];
            }
            $components['query'] = http_build_query($url_var_array);
            $url                 = $components['scheme'] . '://' . $components['host'] . (!empty($components['port']) ? ':' . $components['port'] : '') . $components['path'];
            if (!empty($components['query'])) {
                $url .= '?' . $components['query'];
            }

            return $url;
        }

        /**
         * Returns the address of the page being served, on the site's own address (its display URL, then the request's path and
         * query). It is the request's text as it arrived, not escaped for HTML: escape it where you print it.
         *
         * @return string The full address of the page being served
         */
        function getCurrentURL()
        {
            $base_url = Idno::site()->config()->getDisplayURL();
            $path     = '';
            if ($components = parse_url($base_url)) {
                if ($components['path'] != '/') {
                    $path = substr($components['path'], 1);
                }
            }
            $request_uri = substr($_SERVER['REQUEST_URI'], 1);
            if (!empty($path)) {
                if (substr($request_uri, 0, strlen($path)) == $path) {
                    $request_uri = substr($request_uri, strlen($path));
                }
            }

            return \Idno\Core\Idno::site()->config()->getDisplayURL() . $request_uri;
        }

        /**
         * Returns a version of a URL with the specified variable removed from the address line.
         *
         * @param  string $url           The address to change; the current page's when empty
         * @param  string $variable_name Name of the query variable to remove
         * @return string The address without that variable
         */
        function getURLWithoutVar($url, $variable_name)
        {
            if (empty($url)) {
                $url = $this->getCurrentURL();
            }
            $components = parse_url($url);
            $url_var_array = [];
            if (!empty($components['query'])) {
                parse_str($components['query'], $url_var_array);
            }
            if (!empty($url_var_array[$variable_name])) {
                unset($url_var_array[$variable_name]);
            }
            $components['query'] = http_build_query($url_var_array);
            $url                 = $components['scheme'] . '://' . $components['host'] . (!empty($components['port']) ? ':' . $components['port'] : '') . $components['path'];
            if (!empty($components['query'])) {
                $url .= '?' . $components['query'];
            }

            return $url;
        }

        /**
         * Returns a version of the current page URL with the specified URL variable set to the specified value, replacing one
         * of that name already there.
         *
         * @param  string $variable_name Name of the query variable to set
         * @param  mixed  $value         The value to give it
         * @return string The current page's address with the variable set
         */
        function getCurrentURLWithVar($variable_name, $value)
        {
            $components = parse_url($this->getCurrentURL());
            if (isset($components['query'])) {
                parse_str($components['query'], $url_var_array);
            } else {
                $url_var_array = [];
            }
            $url_var_array[$variable_name] = $value;
            $components['query']           = http_build_query($url_var_array);
            $url                           = $components['scheme'] . '://' . $components['host'] . (!empty($components['port']) ? ':' . $components['port'] : '') . $components['path'];
            if (!empty($components['query'])) {
                $url .= '?' . $components['query'];
            }

            return $url;
        }

        /**
         * Returns a URL with the specified variable added to the address line, replacing one of that name already there. An
         * address that starts with `//` keeps having no scheme.
         *
         * @param  string $variable_name  Name of the query variable to set
         * @param  string $variable_value The value to give it
         * @param  string $url            The address to change; the current page's when empty
         * @return string The address with the variable set
         */
        function getURLWithVar($variable_name, $variable_value, $url = '')
        {
            if (empty($url)) {
                $url = $this->getCurrentURL();
            }
            $blank_scheme = false;
            if (substr($url, 0, 2) == '//') {
                $blank_scheme = true;
                $url          = 'http:' . $url;
            }
            if ($components = parse_url($url)) {
                if (!empty($components['query'])) {
                    parse_str($components['query'], $url_var_array);
                } else {
                    $components['query'] = array();
                }
                $url_var_array[$variable_name] = $variable_value;
                $components['query']           = http_build_query($url_var_array);
                $url                           = $components['scheme'] . '://' . $components['host'] . (!empty($components['port']) ? ':' . $components['port'] : '') . $components['path'];
                if (!empty($components['query'])) {
                    $url .= '?' . $components['query'];
                }
                if ($blank_scheme) {
                    $url = str_replace($components['scheme'] . ':', '', $url);
                }
            }

            return $url;
        }

        /**
         * Returns the URL variable with name $variable_name if it exists; otherwise null.
         *
         * @param  string $variable_name Name of the query variable to read
         * @param  string $url           The address to read; the current page's when empty
         * @return string|array|null The variable's value from the query string; null when the address has no such variable
         */
        function getCurrentURLVar($variable_name, $url = '')
        {
            $url = $url ?: $this->getCurrentURL();
            $query = parse_url($url, PHP_URL_QUERY);

            if ($query) {
                parse_str($query, $url_var_array);
                return $url_var_array[$variable_name] ?? null;
            }

            return null;
        }

        /**
         * Meant to turn a remote image address into one that goes through the site's image proxy. There is no proxy: the
         * address comes back as it was given, local or not, and the other arguments are ignored.
         *
         * @param  string   $url       The address of the image
         * @param  int|null $maxsize   Maximum dimensions of proxied image
         * @param  string|null $transform Transformations. Currently only 'square' is supported.
         * @return string The address that was given
         */
        public function getProxiedImageUrl($url, $maxsize = null, $transform = null)
        {

            // Local urls, just relay.
            if (\Idno\Common\Entity::isLocalAddress($url)) {
                return $url;
            }

            // For now, just return $url anyway.
            $proxied_url = $url;
            return $proxied_url;

        }


        /**
         * Gives an address the scheme the current request uses (`https:` when it came over SSL, otherwise `http:`).
         *
         * @param  string $url        The address to change
         * @param  bool   $match_host If set to true (default), only changes the URI if the host matches the site's host
         * @return string The address with its scheme replaced, or unchanged when the host does not match
         */
        function makeDisplayURL($url, $match_host = true)
        {
            if (Idno::site()->config()->host != parse_url($url, PHP_URL_HOST) && $match_host == true) {
                return $url;
            }
            $scheme = parse_url($url, PHP_URL_SCHEME);
            if (\Idno\Common\Page::isSSL()) {
                $newuri = 'https:';
            } else {
                $newuri = 'http:';
            }

            return str_replace($scheme . ':', $newuri, $url);
        }


        /**
         * Given a URL, fixes it to have a prefix if it needs one: an address that starts with a scheme the profile fields allow
         * (http, https, mailto, tel and a few others) or with `@` is returned as it is, and anything else gets `http://` in front.
         *
         * @param  string $url The address, with or without a scheme
         * @return string The address, with `http://` in front when it had none of the allowed schemes
         */
        function fixURL($url)
        {
            // Keep in sync with icon code in templates/default/entity/User/profile/fields.html.twig (and its `classic` copy)
            return (
                substr($url, 0, 7) == 'http://' ||
                substr($url, 0, 8) == 'https://' ||
                substr($url, 0, 1) == '@' ||
                substr($url, 0, 7) == 'mailto:' ||
                substr($url, 0, 4) == 'tel:' ||
                substr($url, 0, 4) == 'sms:' ||
                substr($url, 0, 6) == 'skype:' ||
                substr($url, 0, 5) == 'xmpp:' ||
                substr($url, 0, 4) == 'sip:' ||
                substr($url, 0, 4) == 'ssh:' ||
                substr($url, 0, 8) == 'spotify:' ||
                substr($url, 0, 8) == 'bitcoin:' ||
                substr($url, 0, 9) == 'ethereum:' ||
                substr($url, 0, 5) == 'nano:' ||
                substr($url, 0, 4) == 'ssb:' ||
                substr($url, 0, 9) == 'facetime:'
            )
                ? $url
                : 'http://' . $url;
        }

        /**
         * The tag the current page is for: the part of the address after `tag/`, as found in the body classes. An empty
         * string on any other page.
         *
         * @return string The tag's name, or an empty string when the page is not a tag page
         */
        function getTag()
        {
            $classes = \Idno\Core\Idno::site()->template()->getBodyClasses();
            preg_match("/page-tag-([\w_]+)/i", $classes, $matches);
            if (!empty($matches) && !empty($matches[1])) {
                return $matches[1];
            }
            return '';
        }

        /**
         * Meant to return the page number of a list; it always returns 0.
         *
         * @return int Always 0
         */
        function getPageNumber()
        {
            if ($offset = $this->getCurrentURLVar('offset')) {

            }
            return 0;
        }
    }
}
