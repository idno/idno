<?php

namespace IdnoPlugins\Text {


    /**
     * A long-form post: an article with a title and a body.
     *
     * The stored fields that matter are `title`, `short_description` (the subtitle), `body` (the text of
     * the article), `tags`, `inreplyto` (an address, or a list of addresses, the article replies to, only
     * http and https ones) and `syndicatedto` (the addresses the pages it replies to say they copy to).
     *
     * It is marked up as an `h-entry`. Other servers get it as an article.
     */
    #[\Idno\Storage\Attribute\AsEntity('article')]
    class Entry extends \Idno\Common\Entity implements \Idno\Common\JSONLDSerialisable
    {

        /**
         * The title, or an empty string when the post has none.
         *
         * @return string The title
         */
        function getTitle()
        {
            if (empty($this->title)) return '';

            return $this->title;
        }

        /**
         * The body as HTML for feeds and other sites, with an empty `u-in-reply-to` link for each address the post replies to.
         *
         * @return string The body as HTML, with the empty links in front of it
         */
        function getDescription()
        {
            $body = $this->body;
            if (!empty($this->inreplyto)) {
                // This is HTML that feeds and other sites are given: an address is printed only if it is an http or https one, and escaped
                foreach ((array) $this->inreplyto as $inreplyto) {
                    if (($address = \Idno\Core\UrlValidator::httpUrl($inreplyto)) !== '') {
                        $body = '<a href="' . htmlspecialchars($address) . '" class="u-in-reply-to"></a>' . $body;
                    }
                }
            }
            return $body;

            if (!empty($this->body)) return $this->body;

            return '';
        }

        /**
         * The address of the post: an address set on it, its canonical one, or `/entry/<id>/<title>` on this site.
         *
         * @return string The address of the post
         */
        function getURL()
        {

            // If we have a URL override, use it
            if (!empty($this->url)) {
                return $this->url;
            }

            if (!empty($this->canonical)) {
                return $this->canonical;
            }

            if (!$this->getSlug() && ($this->getID())) {
                return \Idno\Core\Idno::site()->config()->url . 'entry/' . $this->getID() . '/' . $this->getPrettyURLTitle();
            } else {
                return parent::getURL();
            }

        }

        /**
         * A long-form post is an `article` in the activity stream.
         *
         * @return string Always `article`
         */
        function getActivityStreamsObjectType()
        {
            return 'article';
        }

        /**
         * Marks the feed item as an entry, with the addresses it replies to when it has any.
         *
         * @return array<string, mixed> The type `entry`, and `in-reply-to` when the post replies to something
         */
        function getMetadataForFeed()
        {
            $meta = array('type' => 'entry');
            if ($this->inreplyto) {
                $meta['in-reply-to'] = $this->inreplyto;
            }
            return $meta;
        }

        /**
         * The first picture in the post's body, or the default icon when there is none.
         *
         * @return string The address of the picture, or of the default icon
         */
        function getIcon()
        {
            $doc = new \DOMDocument();
            if (!empty($this->getDescription())) {
                // The description is text a member typed: markup that does not parse is no icon, never a warning
                $previous = libxml_use_internal_errors(true);
                $doc->loadHTML($this->getDescription());
                libxml_clear_errors();
                libxml_use_internal_errors($previous);
                if ($doc) {
                    $xpath = new \DOMXPath($doc);
                    $src   = $xpath->evaluate("string(//img/@src)");
                    if (!empty($src)) {
                        return $src;
                    }
                }
            }
            return parent::getIcon();
        }

        /**
         * Reads the post from the request and saves it.
         *
         * Returns true when it was saved or published, and false, with an error message for the member,
         * when the body is empty. The addresses it replies to are kept only when they are http or https
         * ones, and the pages they name are asked where they are copied to. A public post is announced to
         * the sites it links to by webmention.
         *
         * @return bool True when the post was saved or published; false when the body is empty or the save failed
         */
        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            // The words typed are in the post even when it cannot be saved (an article with no body), so the form drawn again shows them
            $this->title = \Idno\Core\Idno::site()->currentPage()->getTextInput('title');
            $this->short_description = \Idno\Core\Idno::site()->currentPage()->getTextInput('subtitle');
            $inreplyto = \Idno\Core\Idno::site()->currentPage()->getInput('inreplyto');
            // One address, or the list the form posts: only text is kept, so a field sent as something else is empty
            if (is_array($inreplyto)) {
                $inreplyto = array_values(array_filter($inreplyto, function ($v) {
                    return is_string($v) && trim($v) !== '';
                }));
            } elseif (!is_string($inreplyto)) {
                $inreplyto = '';
            }
            // Only an http or https address is kept: the address is printed into the post and another site is asked about it
            $inreplyto = is_array($inreplyto)
                ? array_values(array_filter(array_map([\Idno\Core\UrlValidator::class, 'httpUrl'], $inreplyto), fn ($v) => $v !== ''))
                : \Idno\Core\UrlValidator::httpUrl($inreplyto);
            $this->inreplyto = $inreplyto;
            $this->tags  = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $access      = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            $this->setAccessFromRequest($access);
            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }
            if (!empty($body)) {

                $this->body  = $body;

                // TODO fetch syndicated reply targets asynchronously (or maybe on-demand, when syndicating?)
                if (!empty($inreplyto)) {
                    if (is_array($inreplyto)) {
                        foreach ($inreplyto as $inreplytourl) {
                            $this->syndicatedto = \Idno\Core\Webmention::addSyndicatedReplyTargets($inreplytourl, $this->syndicatedto);
                        }
                    } else {
                        $this->syndicatedto = \Idno\Core\Webmention::addSyndicatedReplyTargets($inreplyto);
                    }
                    // What the other page says it was syndicated to is its own claim: only http and https addresses are kept
                    $this->syndicatedto = array_values(array_filter(array_map([\Idno\Core\UrlValidator::class, 'httpUrl'], (array) $this->syndicatedto), fn ($v) => $v !== ''));
                }

                $publish_status = \Idno\Core\Idno::site()->currentPage()->getTextInput('publish_status', 'published');

                if ($publish_status === 'draft') {
                    if ($this->saveAsDraft()) {
                        return true;
                    }
                } else {
                    $this->setPublishStatus('published');
                    if ($this->publish($new)) {

                        if ($this->getAccess() == 'PUBLIC') {
                            \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getTitle() . ' ' . $this->getDescription()));
                        }

                        return true;
                    }
                }
            } else {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Add some text before saving your post.'));
            }

            return false;

        }

        /**
         * Tells the sites this post linked to that it is gone, when it announced mentions.
         */
        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getTitle() . ' ' . $this->getDescription()));
            }
        }

        /**
         * The post as a schema.org `BlogPosting`.
         *
         * @param  array $params Options the caller passes along; not used
         * @return array The JSON-LD description of the post
         */
        public function jsonLDSerialise(array $params = array())
        {
            $json = [
                "@context" => "http://schema.org",
                "@type" => 'BlogPosting',
                'dateCreated' => date('c', $this->getCreatedTime()),
                'datePublished' => date('c', $this->getCreatedTime()),
                'author' => [
                    "@type" => "Person",
                    "name" => $this->getOwner()->getName()
                ],
                'headline' => $this->getTitle(),
                'description' => $this->getShortDescription(),
                'text' => $this->body,
                'url' => $this->getUrl(),
                'image' => $this->getIcon()
            ];

            return $json;
        }

    }

}
