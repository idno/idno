<?php

    /**
     * Webmention: tells other sites when a post links to them, and helps read the pages that
     * other sites link back with.
     *
     * Sending: queueMentions() queues a post's links, the queue worker's `webmention/sendall` event
     * runs pingMentions(), and each link's page is asked for its webmention endpoint and notified.
     * Nothing is sent from a private site or during an import.
     *
     * Reading: the Microformats 2 helpers (parseContent(), findRepresentativeHEntry(),
     * findAuthorHCard(), and the others) are used by whatever receives or follows a webmention to
     * work out who wrote a page and what it says. Every page fetched here belongs to someone else,
     * so it goes through the remote client.
     *
     * The component also advertises the site's endpoint (`/webmention/`) in `Link` headers.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    class Webmention extends \Idno\Common\Component
    {

        private static $mentionClient = false;

        /**
         * Get the MentionClient singleton (initializes on first use).
         *
         * @return \Idno\Core\MentionClient
         */
        private static function mentionClient()
        {
            if (!self::$mentionClient) {
                self::$mentionClient = new \Idno\Core\MentionClient();

                if (!empty(\Idno\Core\Idno::site()->config()->proxy_string)) {
                    self::$mentionClient->setProxy(\Idno\Core\Idno::site()->config()->proxy_string);
                }
            }

            return self::$mentionClient;
        }

        /**
         * Pings mentions from a given page to any linked pages. Each link is tried on its own, so one
         * failure does not stop the others.
         *
         * @param  string $pageURL Page URL
         * @param  string $text    The text to mine for links. With no text, the client reads the page at
         *                         `$pageURL` itself and mentions what it links to.
         * @return int|bool The number of pings that were accepted. False on a private site, and true
         *                  (nothing sent) during an import or when the request asked for no webmentions.
         */
        static function pingMentions($pageURL, $text)
        {
            // There's no point in sending webmentions to private resources
            if (!Idno::site()->config()->isPublicSite()) {
                return false;
            }

            // An import brings in history, not news (Idno\Portability\ImportMode)
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return true;
            }

            if ($current_page = \Idno\Core\Idno::site()->currentPage()) {
                if ($nowebmention = $current_page->getInput('nomention') || defined('IDNO_NOMENTION')) {
                    return true;
                }
            }

            // With no text there is nothing to mine, and the client reads the page itself instead
            if (!$text) {
                return self::mentionClient()->sendMentions($pageURL, $text);
            }

            // Each link on its own: one that fails must not stop the links after it, nor fail the event
            // that is running this (a failed event is not run again, so the links already sent are not
            // sent twice)
            $client   = self::mentionClient();
            $accepted = 0;
            foreach (MentionClient::findOutgoingLinks($text) as $target) {
                try {
                    if ($client->sendFirstSupportedMention($pageURL, $target)) {
                        $accepted++;
                    }
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->warning('Webmention to ' . preg_replace('/[^\x20-\x7e]/', '?', substr((string) $target, 0, 200)) . ' failed: ' . $e::class);
                }
            }

            return $accepted;
        }

        /**
         * Sends webmentions from a post to the pages its text links to, through the queue: the one way a
         * content type announces a post. With the asynchronous queue the save returns at once and the
         * worker does the sending (the event `webmention/sendall`, run as the user who saved the post);
         * otherwise the queue runs the event at once, as a direct call would have.
         *
         * Whether to send is decided HERE, in the request, because the worker has no request: nothing is
         * queued while an import is running, when the request asks for no webmentions (`nomention`, the
         * constant IDNO_NOMENTION) or on a site that is not public. pingMentions() asks again when the
         * event runs, so an event that is queued anyway still announces nothing during an import.
         *
         * @param string $pageURL The address of the post
         * @param string $text    The text of the post with its addresses made into links (the template's
         *                        parseURLs()): built in the request, because the worker has no template state
         */
        static function queueMentions(string $pageURL, string $text): void
        {
            if (!Idno::site()->config()->isPublicSite()) {
                return;
            }

            if (\Idno\Core\Idno::announcementsSuppressed() || defined('IDNO_NOMENTION')) {
                return;
            }

            if (($current_page = \Idno\Core\Idno::site()->currentPage()) && $current_page->getInput('nomention')) {
                return;
            }

            Idno::site()->queue()->enqueue('default', 'webmention/sendall', [
                'source' => $pageURL,
                'text'   => $text,
            ]);
        }

        /**
         * Send a webmention from one address to another, without looking through any HTML for links.
         * Used for a single known target, such as the post a reply answers.
         *
         * @param  string $sourceURL The address of your post.
         * @param  string $targetURL The address being mentioned.
         * @return bool Whether the target accepted it. False on a private site.
         */
        static function sendWebmentionPayload($sourceURL, $targetURL)
        {
            // A private site tells nobody that something was posted on it, the page a reply answers included
            if (!Idno::site()->config()->isPublicSite()) {
                return false;
            }

            return self::mentionClient()->sendFirstSupportedMention($sourceURL, $targetURL);
        }

        /**
         * Does the supplied page support webmentions?
         *
         * @param  string $pageURL
         * @param  bool   $sourceBody Not used.
         * @return string|false The page's webmention endpoint, or false when it has none.
         */
        static function supportsMentions($pageURL, $sourceBody = false)
        {
            // TODO check pingback here too?
            return self::mentionClient()->discoverWebmentionEndpoint($pageURL);
        }

        /**
         * Given an array of URLs (or an empty array) and a target URL to check,
         * adds any rel="syndication" and u-syndication URLs in the target to the array. A reply
         * to a post that was copied elsewhere can then be sent to the copies too.
         *
         * @param  string $url
         * @param  array  $inreplyto The addresses so far. Nothing already in it is added twice.
         * @param  array  $response  (optional) response from fetching $url
         * @return array The addresses, with those found added. Unchanged when the page cannot be
         *               fetched or does not answer with a 2xx status.
         */
        static function addSyndicatedReplyTargets($url, $inreplyto = array(), $response = false)
        {
            $inreplyto = (array) $inreplyto;

            if (!$response) {
                $response = \Idno\Core\Webservice::safeSend('get', $url);
            }

            if ($response && $response['response'] >= 200 && $response['response'] < 300) {
                if ($mf2 = self::parseContent($response['content'], $url)) {
                    // first check rel-syndication
                    if (!empty($mf2['rels']['syndication'])) {
                        if (is_array($mf2['rels']['syndication'])) {
                            foreach ($mf2['rels']['syndication'] as $syndication) {
                                if (!in_array($syndication, $inreplyto) && !empty($syndication)) {
                                    $inreplyto[] = $syndication;
                                }
                            }
                        }
                    }

                    // then look for u-syndication
                    if ($entry = self::findRepresentativeHEntry($mf2, $url, ['h-entry', 'h-event'])) {
                        if (!empty($entry['properties']['syndication'])) {
                            foreach ($entry['properties']['syndication'] as $syndication) {
                                if (!in_array($syndication, $inreplyto) && is_string($syndication)) {
                                    $inreplyto[] = $syndication;
                                }
                            }
                        }
                    }
                }
            }

            return $inreplyto;
        }

        /**
         * Parses a given set of HTML for Microformats 2 content
         *
         * @param  string $content HTML to parse
         * @param  string $url     Optionally, the source URL of the content, so relative URLs can be parsed into absolute ones
         * @return array|false The parsed document (`items`, `rels`, `rel-urls`), or false when it
         *                     cannot be parsed.
         */
        static function parseContent($content, $url = null)
        {
            $parser = new \Mf2\Parser($content, $url);
            try {
                $return = $parser->parse();
            } catch (\Exception $e) {
                $return = false;
            }

            return $return;
        }

        /**
         * Given a microformats document, find the "primary" item of a given type or types.
         * Primary means either a) it is the only item of that type at the top level,
         * or b) it is the first item that has the current page as its u-url
         *
         * Items inside an h-feed are considered when there are none at the top level.
         *
         * @param  array        $mf2   parsed mf2 document
         * @param  string       $url   the source url of the document
         * @param  array|string $types the type or types of an item to consider
         * @return array|false the parsed mf2 item, or false when there is no item or it cannot be
         *                     told which one is primary
         */
        static function findRepresentativeHEntry($mf2, $url, $types=['h-entry'])
        {
            $types = (array) $types;

            $items = [];
            foreach ($mf2['items'] as $item) {
                foreach ($types as $type) {
                    if (isset($item['type']) && in_array($type, $item['type'])) {
                        $items[] = $item;
                        break;
                    }
                }
            }

            // If no items found at top level, check inside h-feed children
            if (count($items) == 0) {
                foreach ($mf2['items'] as $item) {
                    if (isset($item['type']) && in_array('h-feed', $item['type']) && !empty($item['children'])) {
                        foreach ($item['children'] as $child) {
                            foreach ($types as $type) {
                                if (isset($child['type']) && in_array($type, $child['type'])) {
                                    $items[] = $child;
                                    break;
                                }
                            }
                        }
                    }
                }
            }

            // if there is only one h-entry on the page, then it's primary
            if (count($items) == 1) {
                return $items[0];
            }

            // if there are more items, then looks like a feed, so we'll ignore it
            // ... unless one of the entry's "url" values is the current page
            if (count($items) > 1) {
                foreach ($items as $item) {
                    if (!empty($item['properties']['url']) && in_array($url, $item['properties']['url'])) {
                        return $item;
                    }
                }
            }

            return false;
        }

        /**
         * Given a mf2 entry, try to find its author h-card. First check its "author"
         * property. Then check the top-level h-cards. If there is one and only one, return it.
         * Failing that, an author written as plain text becomes a minimal h-card holding its `url`
         * (when the text is an address) or its `name`.
         *
         * @param  array  $mf2  the full parsed mf2 document
         * @param  string $url  the url of the document
         * @param  array  $item the mf2 item in question
         * @return array|false an h-card representing the author of this document
         */
        static function findAuthorHCard($mf2, $url, $item)
        {
            if ($item && isset($item['properties']['author'])) {
                // look for an author h-card
                foreach ($item['properties']['author'] as $author) {
                    if (is_array($author) && isset($author['type']) && in_array('h-card', $author['type'])) {
                        return $author;
                    }
                }
            }

            // fallback to top-level hcard if there is 1 and only 1
            // TODO follow http://indiewebcamp.com/authorship
            $hcards = [];
            foreach ($mf2['items'] as $item) {
                if (isset($item['type']) && in_array('h-card', $item['type'])) {
                    $hcards[] = $item;
                }
            }

            if (count($hcards) === 1) {
                return $hcards[0];
            }

            if ($item && isset($item['properties']['author'])) {
                // look for an author name or url
                foreach ($item['properties']['author'] as $author) {
                    if (is_string($author)) {
                        if (filter_var($author, FILTER_VALIDATE_URL)) {
                            return ['type'       => ['h-card'],
                                    'properties' => ['url' => [$author]]];
                        } else {
                            return ['type'       => ['h-card'],
                                    'properties' => ['name' => [$author]]];
                        }
                    }
                }
            }

            return false;
        }

        /**
         * Given a source and HTML content, return the value of the <title> tag. The title is page text:
         * escape it before you print it.
         *
         * @param  string $source_content the fetched HTML content
         * @param  string $source         url for the source
         * @return string title of the document or its url if no title is found
         */
        static function getTitleFromContent($source_content, $source)
        {
            try {
                $dom = new \DOMDocument();
                $dom->loadHTML($source_content);
                $xpath = new \DOMXPath($dom);
                foreach ($xpath->query('//title') as $element) {
                    return $element->textContent;
                }
            } catch (\Exception $e) {
                // Do nothing
            }
            return $source; // url is the best we can do
        }

        /**
         * Given a fetched page, returns the kind of response it is: `reply` when it holds an h-entry,
         * `rsvp` when it holds an h-event (which wins), and `comment` otherwise.
         *
         * @param  array $content A response from Webservice, with the page's HTML under `content`.
         * @return string `comment`, `reply` or `rsvp`
         */
        static function getActionTypeFromHTML($content)
        {
            $share_type = 'comment';
            if ($mf2 = \Idno\Core\Webmention::parseContent($content['content'])) {
                if (!empty($mf2['items'])) {
                    foreach ($mf2['items'] as $item) {
                        if (!empty($item['type'])) {
                            if (in_array('h-entry', $item['type'])) {
                                $share_type = 'reply';
                            }
                            if (in_array('h-event', $item['type'])) {
                                $share_type = 'rsvp';
                            }
                        }
                    }
                }
            }

            return $share_type;
        }

        /**
         * Given a URL, fetches the page and returns a user icon from it (or false)
         *
         * @param  string $url
         * @return string|false A proxied copy's address, or false when the page has no h-card photo.
         */
        static function getIconFromURL($url)
        {
            if ($content = Webservice::safeSend('get', $url)) {
                return self::getIconFromWebsiteContent($content['content'], $url);
            }

            return false;
        }

        /**
         * Retrieve a user's icon from a given homepage: the first photo of the first h-card that has one,
         * as a square 300 pixel image from the site's image proxy.
         *
         * @param  string $content The content of the page
         * @param  string $url     The URL of the page
         * @return string|false The icon's address, or false when there is none.
         */
        static function getIconFromWebsiteContent($content, $url)
        {
            if ($mf2 = self::parseContent($content, $url)) {
                $mf2 = (array)$mf2;
                foreach ($mf2['items'] as $item) {

                    // Figure out what kind of Microformats 2 item we have
                    if (!empty($item['type']) && is_array($item['type'])) {
                        foreach ($item['type'] as $type) {

                            switch ($type) {
                                case 'h-card':
                                    if (!empty($item['properties'])) {
                                        if (!empty($item['properties']['name'])) {
                                            $mentions['owner']['name'] = $item['properties']['name'][0];
                                        }
                                        if (!empty($item['properties']['url'])) {
                                            $mentions['owner']['url'] = $item['properties']['url'][0];
                                        }
                                        if (!empty($item['properties']['photo'])) {

                                            return \Idno\Core\Idno::site()->template()->getProxiedImageUrl($item['properties']['photo'][0], 300, 'square');

                                        }
                                    }
                                    break;
                            }

                        }
                    }

                }
            }

            return false;
        }

        /**
         * Nothing to set up. Everything Webmention does is attached in registerEventHooks().
         */
        function init()
        {
        }

        /**
         * Claims the `/webmention/` address in the route table. The endpoint itself is answered by a controller.
         */
        function registerPages()
        {
            // The endpoint is served by a controller (Idno\Http\Controller\WebmentionController); the placeholder keeps its place in the route table
            \Idno\Core\Idno::site()->routes()->addRoute('/webmention/?', \Idno\Legacy\ControllerRoute::class, true);
        }

        /**
         * Attaches Webmention to the site's events: `page/head` sends the endpoint `Link` headers (not to
         * a visitor a private site refuses), `webmention/sendall` runs pingMentions() for a queued post,
         * and `webmention/send` sends one mention with sendWebmentionPayload(). Each sets the event's
         * response to the result.
         */
        function registerEventHooks()
        {

            // Add webmention headers to the top of the page
            Idno::site()->events()->addListener(
                'page/head', function (Event $event) {
                    // (a process that handles a request without sending it, as a test does, has output already)
                    // (nor to a visitor of a private site who is refused: they cannot send one)
                    if (!headers_sent() && !Idno::site()->template()->visitorIsRefused()) {
                        header('Link: <' . \Idno\Core\Idno::site()->config()->getURL() . 'webmention/>; rel="http://webmention.org/"', false);
                        header('Link: <' . \Idno\Core\Idno::site()->config()->getURL() . 'webmention/>; rel="webmention"', false);
                    }
                }
            );

            Idno::site()->events()->addListener(
                'webmention/sendall', function (Event $event) {
                    $data = $event->data();
                    $result = self::pingMentions($data['source'], $data['text']);
                    $event->setResponse($result);
                }
            );

            Idno::site()->events()->addListener(
                'webmention/send', function (Event $event) {
                    $data = $event->data();
                    $result = self::sendWebmentionPayload($data['source'], $data['target']);
                    $event->setResponse($result);
                }
            );

        }

    }

}
