<?php

namespace Idno\Entities {

    use Idno\Common\Component;

    /**
     * What the site learned about an address when it fetched the page: its title, description, Open Graph tags,
     * oEmbed permission and any microformats. It is stored so a link in a post can be shown as a card without fetching the
     * page again. `source_url` is the address and `data` holds what was found.
     */
    #[\Idno\Storage\Attribute\AsEntity('unfurled_url')]
    #[\Idno\Storage\Attribute\IndexedField('source_url')]
    class UnfurledUrl extends BaseObject
    {

        /**
         * Reads the Open Graph (and similar social card) tags out of a page's HTML. Adapted from https://github.com/mapkyca/php-ogp.
         *
         * @param  string $content The page's HTML
         * @return array|false The tags found, keyed by property
         */
        private static function parseHeaders($content)
        {
            return \ogp\Parser::parse($content);
        }

        /**
         * Says whether the page's site is one the site trusts to supply oEmbed markup (YouTube, Vimeo, SoundCloud and a few more), so
         * that not every domain can push embed code onto a page. A leading `www.` is ignored.
         *
         * @return bool False for any other site, and when the address has no host
         */
        public function isOEmbedWhitelisted()
        {

            $host = parse_url($this->source_url, PHP_URL_HOST);

            if (!empty($host)) {
                $host = str_replace('www.', '', $host);
                return in_array(
                    $host, [
                    'youtube.com',
                    'youtu.be',
                    'instagram.com',
                    'soundcloud.com',
                    'twitter.com',
                    'vimeo.com',
                    'amazon.com',
                    'amazon.co.uk',
                    'radiopublic.com',
                    ]
                );
            }

            return false;
        }

        /**
         * Fetches an address and keeps what it learns about the page in `data` (Open Graph tags, plus its microformats under `mf2`) and the
         * address in `source_url`. Nothing is saved: call save() afterwards.
         *
         * Only a valid address that resolves to a public IP address is fetched. One that resolves to a private or reserved
         * address is refused and logged.
         *
         * @param  string $url The address of the page to fetch
         * @return bool True when the page was fetched and what it held was kept in `data`; false when the address was refused or
         *              invalid, or the page came back empty
         */
        public function unfurl($url)
        {

            $url = trim($url);
            $unfurled = [];

            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                return false;
            }

            // Block requests to private/reserved IP ranges (SSRF protection)
            $host = parse_url($url, PHP_URL_HOST);
            if (empty($host)) {
                return false;
            }
            $ip = gethostbyname($host);
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                \Idno\Core\Idno::site()->logging()->warning("Blocked unfurl request to private/reserved address: {$url}");
                return false;
            }

            $contents = \Idno\Core\Webservice::safeFileGetContents($url);
            if (!empty($contents)) {

                // Extract OpenGraph/Facebook/Twitter stuff
                $graphheaders = self::parseHeaders($contents);
                if (!empty($graphheaders)) {
                    $unfurled = array_merge($unfurled, $graphheaders);
                }

                // The page's microformats, whether or not it has social card tags (an IndieWeb post often has none)
                $parser = new \Mf2\Parser($contents, $url);
                try {
                    $mf2 = $parser->parse();
                    if (!empty($mf2['items'])) {
                        $unfurled['mf2'] = $mf2;
                    }
                } catch (\Exception $e) {
                    \Idno\Core\Idno::site()->logging()->debug($e->getMessage());
                }

                $this->data = $unfurled;
                $this->source_url = $url;

                return true;
            }

            return false;
        }

        /**
         * Finds the stored result for an address.
         *
         * @param  string $url The address that was unfurled
         * @return UnfurledUrl|false|null The stored result, none when there is nothing for it, or false for anything but a non-empty string
         */
        public static function getBySourceURL($url)
        {
            if (!is_string($url) || $url === '') {
                return false;
            }
            return static::getOne(['source_url' => $url]);
        }

    }

}
