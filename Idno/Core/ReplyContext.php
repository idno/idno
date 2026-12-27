<?php

namespace Idno\Core {

    /**
     * Reply context: who wrote the post a reply answers, and what it said, shown above the reply.
     *
     * A post of this site is read when the reply is drawn (and only if the reader may read it), so nothing is stored for it. A page of another
     * site is never fetched while a page is drawn or a post is saved: publishing a reply queues `replycontext/fetch`, the queue worker fetches
     * the page through the remote client (a stored UnfurledUrl is reused, so one page is fetched once), reads its Microformats (or, with none,
     * its title and description) and stores what it found on the reply as `reply_context`, keyed by the address. Until the worker has run, and
     * when the page gives nothing, the reply shows the link alone.
     */
    class ReplyContext extends \Idno\Common\Component
    {

        /// How many of a reply's targets get a context
        const TARGETS = 3;

        /// How long the quoted text may be, in characters
        const LENGTH = 280;

        /**
         * The addresses a post answers, as http or https addresses: at most TARGETS of them.
         *
         * @param  \Idno\Common\Entity $reply The reply: the post whose `inreplyto` names the addresses
         * @return list<string> The addresses, without duplicates, in the reply's order
         */
        public static function targets($reply)
        {
            $targets = [];
            foreach ((array) $reply->inreplyto as $address) {
                $address = is_string($address) ? UrlValidator::httpUrl($address) : '';
                if ($address !== '' && !in_array($address, $targets, true)) {
                    $targets[] = $address;
                }
            }

            return array_slice($targets, 0, self::TARGETS);
        }

        /**
         * Text as one line of plain text of at most LENGTH characters, with an ellipsis when it was cut.
         *
         * @param  mixed $text The text, which may hold HTML; anything that is not a string gives an empty excerpt
         * @return string The excerpt, an empty string when there is no text
         */
        public static function excerpt($text)
        {
            $text = is_string($text) ? $text : '';
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if (mb_strlen($text) > self::LENGTH) {
                $text = rtrim(mb_substr($text, 0, self::LENGTH - 1)) . '…';
            }

            return $text;
        }

        /**
         * Whether a title only repeats the start of the text (a note's title is its first words, often cut with an ellipsis): it is then said once.
         *
         * @param  string $title The post's title
         * @param  string $text  The post's text, as excerpt() gives it
         * @return bool True when both are not empty and the title is only the start of the text (or nothing but dots)
         */
        private static function repeats($title, $text)
        {
            $stem = rtrim($title, ". \u{2026}");

            return $title !== '' && $text !== '' && ($stem === '' || str_starts_with($text, $stem));
        }

        /**
         * The context of a page of another site, from what UnfurledUrl::unfurl() kept of it: its main Microformats entry (the author's card, the
         * text, the date) when it has one, otherwise its title and description. Every value is another site's word: the addresses are http or
         * https ones or empty, and the rest is plain text for the template to escape.
         *
         * @param  string $url  The page's address
         * @param  mixed  $data What was kept of the page
         * @return array|null With the keys url, domain, title, text, author_name, author_url, author_image and published (a timestamp, or 0);
         *                    null when the page gave neither a text nor a title
         */
        public static function fromPage($url, $data)
        {
            $url = UrlValidator::httpUrl($url);
            if ($url === '') {
                return null;
            }
            $data    = is_array($data) ? $data : [];
            $preview = LinkPreview::buildPreviewFromData($url, $data);
            $context = [
                'url'          => $url,
                'domain'       => (string) $preview['domain'],
                'title'        => self::excerpt($preview['title']),
                'text'         => self::excerpt($preview['description']),
                'author_name'  => '',
                'author_url'   => '',
                'author_image' => '',
                'published'    => 0,
            ];

            $mf2   = isset($data['mf2']) && is_array($data['mf2']) && isset($data['mf2']['items']) && is_array($data['mf2']['items']) ? $data['mf2'] : null;
            $entry = $mf2 ? Webmention::findRepresentativeHEntry($mf2, $url, ['h-entry', 'h-event']) : false;
            if (is_array($entry) && isset($entry['properties']) && is_array($entry['properties'])) {
                $first = static function (string $name) use ($entry) {
                    $values = $entry['properties'][$name] ?? null;

                    return is_array($values) && $values !== [] ? reset($values) : null;
                };
                $content = $first('content');
                $content = is_array($content) ? ($content['value'] ?? '') : $content;
                $summary = $first('summary');
                $name    = $first('name');
                $text    = self::excerpt(is_string($content) && trim($content) !== '' ? $content : $summary);
                if ($text !== '') {
                    $context['text'] = $text;
                }
                if (is_string($name) && self::excerpt($name) !== '') {
                    $context['title'] = self::excerpt($name);
                }
                $published = $first('published') ?? $first('start');
                if (is_string($published) && ($time = strtotime($published)) !== false && $time > 0) {
                    $context['published'] = $time;
                }
                $author = Webmention::findAuthorHCard($mf2, $url, $entry);
                if (is_array($author) && isset($author['properties']) && is_array($author['properties'])) {
                    $of = static function (string $name) use ($author) {
                        $value = $author['properties'][$name][0] ?? '';
                        $value = is_array($value) ? ($value['value'] ?? '') : $value;

                        return is_string($value) ? $value : '';
                    };
                    $context['author_name']  = self::excerpt($of('name'));
                    $context['author_url']   = UrlValidator::httpUrl($of('url'));
                    $context['author_image'] = UrlValidator::httpUrl($of('photo'));
                }
            }
            // A note's name is its text: said once
            if (self::repeats($context['title'], $context['text'])) {
                $context['title'] = '';
            }
            if ($context['text'] === '' && $context['title'] === '') {
                return null;
            }

            return $context;
        }

        /**
         * The context of a post of this site, in the shape fromPage() gives.
         *
         * @param  \Idno\Common\Entity $target The post the reply answers
         * @param  string              $url    The address the reply names it by
         * @return array|null null when the post has neither a text nor a title
         */
        public static function fromPost($target, $url)
        {
            $owner = $target->getOwner();
            $text  = self::excerpt((string) $target->getDescription());
            $title = self::excerpt((string) $target->getTitle());
            if (self::repeats($title, $text)) {
                $title = '';
            }
            if ($text === '' && $title === '') {
                return null;
            }

            return [
                'url'          => UrlValidator::httpUrl($url),
                'domain'       => '',
                'title'        => $title,
                'text'         => $text,
                'author_name'  => $owner instanceof \Idno\Entities\User ? self::excerpt((string) $owner->getTitle()) : '',
                'author_url'   => $owner instanceof \Idno\Entities\User ? UrlValidator::httpUrl((string) $owner->getDisplayURL()) : '',
                'author_image' => $owner instanceof \Idno\Entities\User ? UrlValidator::httpUrl((string) $owner->getIcon()) : '',
                'published'    => (int) $target->created,
                'local'        => true,
            ];
        }

        /**
         * The contexts of a reply, for whoever is reading: one for each target that has one, in the reply's order.
         *
         * @param  \Idno\Common\Entity $reply The reply whose targets get a context
         * @return list<array> The contexts, one for each target that has one
         */
        public static function of($reply)
        {
            $stored   = is_array($reply->reply_context) ? $reply->reply_context : [];
            $contexts = [];
            foreach (self::targets($reply) as $url) {
                $context = null;
                if (Webmention::isOwnAddress($url)) {
                    // (found only if the reader may read it)
                    $target = \Idno\Common\Entity::getByURL($url);
                    if ($target instanceof \Idno\Common\Entity && !($target instanceof \Idno\Entities\User) && (string) $target->getID() !== (string) $reply->getID()) {
                        $context = self::fromPost($target, $url);
                    }
                } elseif (isset($stored[$url]) && is_array($stored[$url])) {
                    $context = $stored[$url] + ['url' => $url, 'domain' => '', 'title' => '', 'text' => '', 'author_name' => '', 'author_url' => '', 'author_image' => '', 'published' => 0];
                }
                if ($context !== null) {
                    $contexts[] = $context;
                }
            }

            return $contexts;
        }

        /**
         * Listens for `published`, queuing `replycontext/fetch` for each page of another site the post answers and has no context for, and
         * handles that event in the queue worker. The event's response says `ok`, `already_cached`, `unfurl_failed` or `nothing_found`.
         */
        function registerEventHooks()
        {
            Idno::site()->events()->addListener(
                'published', function (Event $event) {
                    $object = $event->data()['object'] ?? null;
                    if (!$object instanceof \Idno\Common\Entity) {
                        return;
                    }
                    $stored = is_array($object->reply_context) ? $object->reply_context : [];
                    foreach (self::targets($object) as $url) {
                        if (!isset($stored[$url]) && !Webmention::isOwnAddress($url)) {
                            Idno::site()->queue()->enqueue('default', 'replycontext/fetch', ['entity_id' => (string) $object->_id, 'url' => $url]);
                        }
                    }
                }
            );

            Idno::site()->events()->addListener(
                'replycontext/fetch', function (Event $event) {
                    $data     = $event->data();
                    $entityId = is_string($data['entity_id'] ?? null) ? $data['entity_id'] : '';
                    $url      = is_string($data['url'] ?? null) ? $data['url'] : '';
                    $entity   = $entityId !== '' && $url !== '' ? \Idno\Common\Entity::getByID($entityId) : null;
                    if (!$entity instanceof \Idno\Common\Entity || !in_array($url, self::targets($entity), true) || Webmention::isOwnAddress($url)) {
                        return;
                    }
                    $stored = is_array($entity->reply_context) ? $entity->reply_context : [];
                    if (isset($stored[$url])) {
                        $event->setResponse(['status' => 'already_cached']);

                        return;
                    }

                    $unfurled = \Idno\Entities\UnfurledUrl::getBySourceURL($url);
                    if (empty($unfurled)) {
                        $unfurled = new \Idno\Entities\UnfurledUrl();
                        $unfurled->setAccess('PUBLIC');
                        if (!$unfurled->unfurl($url)) {
                            $event->setResponse(['status' => 'unfurl_failed']);

                            return;
                        }
                        $unfurled->save();
                    }

                    $context = self::fromPage($url, $unfurled->data);
                    if ($context === null) {
                        $event->setResponse(['status' => 'nothing_found']);

                        return;
                    }
                    // The context is the site's own copy of another page, and no server is sent it: storing it is no edit of the post
                    $stored[$url] = $context;
                    $entity->reply_context = $stored;
                    $entity->saveLocalChange(true);

                    $event->setResponse(['status' => 'ok', 'context' => $context]);
                }
            );
        }
    }

}
