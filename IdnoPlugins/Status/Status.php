<?php

namespace IdnoPlugins\Status {

    /**
     * A status update: a short post of text, which may be a reply to a page on another site.
     *
     * The stored fields that matter are `body` (the text, kept as typed and escaped where it is drawn),
     * `inreplyto` (one address or a list of addresses this post replies to, only http and https ones),
     * `syndicatedto` (the addresses the pages it replies to say they copy to, found when the post is
     * saved), and `tags`.
     *
     * Other servers get it as a note. It is written to AT Protocol as text with its reply addresses.
     */
    #[\Idno\Storage\Attribute\AsEntity('status')]
    class Status extends \Idno\Common\Entity
    {

        /**
         * The first few words of the text, followed by "..." when there is more, or "Status update" when the text is empty.
         *
         * @return string The first words of the text, or "Status update" when it is empty
         */
        function getTitle()
        {
            $title = trim($this->getShortDescription(7));
            if (empty($title)) {
                $title = \Idno\Core\Idno::site()->language()->_('Status update');
            } else if ($title != trim($this->getShortDescription())) $title .= ' ...';

            return $title;
        }

        /**
         * The post as HTML for feeds and other sites: the text, with an empty `u-in-reply-to` link for each address it replies to or that those pages copy to.
         *
         * @return string The text with the empty reply links in front of it
         */
        function getDescription()
        {
            // This is HTML that feeds and other sites are given: an address is printed only if it is an http or https one, and escaped
            $body = $this->body;
            foreach ((array) $this->inreplyto as $inreplyto) {
                if (($address = \Idno\Core\UrlValidator::httpUrl($inreplyto)) !== '') {
                    $body = '<a href="' . htmlspecialchars($address) . '" class="u-in-reply-to"></a>' . $body;
                }
            }
            foreach ((array) $this->syndicatedto as $syndicated) {
                if (($address = \Idno\Core\UrlValidator::httpUrl($syndicated)) !== '') {
                    $body = '<a href="' . htmlspecialchars($address) . '" class="u-in-reply-to"></a>' . $body;
                }
            }

            return $body;
        }

        /**
         * A status update is a `note` in the activity stream.
         *
         * @return string Always `note`
         */
        function getActivityStreamsObjectType()
        {
            return 'note';
        }

        /**
         * A status update is written to the member's AT Protocol account as its text, with the addresses it replies to.
         *
         * @param array $source What the site writes for any post, which this adds the `status` values to
         * @return array The values to write: `$source` with `kind`, `text` and `reply_to` set
         */
        function asAtProtoSource(array $source): ?array
        {
            $source['kind']     = 'status';
            $source['text']     = is_string($this->body) ? $this->body : '';
            $source['reply_to'] = array_values((array) $this->inreplyto);

            return $source;
        }

        /**
         * Marks the feed item as a status, or as a reply (with the addresses) when it has any.
         *
         * @return array<string, mixed> The feed metadata: `type` is `status`, or `reply` with `in-reply-to` set when the post replies to something
         */
        function getMetadataForFeed()
        {
            $meta = array('type' => 'status');
            if ($this->inreplyto) {
                $meta['in-reply-to'] = $this->inreplyto;
                $meta['type'] = 'reply';
            }
            return $meta;
        }

        /**
         * Reads the post from the request and saves it.
         *
         * Returns true when it was saved or published, and false, with an error message for the member,
         * when the text is empty. The addresses it replies to are kept only when they are http or https
         * ones, and the pages they name are asked where they are copied to. A public post is announced to
         * those pages by webmention.
         *
         * @return bool True when the post was saved or published; false when the text is empty or saving failed
         */
        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body      = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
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
            $tags      = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $access    = \Idno\Core\Idno::site()->currentPage()->getInput('access');

            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }

            // What the member chose and typed is in the post even when it cannot be saved (no words), so the form drawn again shows it
            $this->tags = $tags;
            $this->setAccessFromRequest($access);
            if (!empty($inreplyto)) {
                $this->inreplyto = $inreplyto;
            }

            if (!empty($body) || ('0' === $body)) {
                $this->body      = $body;

                // TODO fetch syndicated reply targets asynchronously (or maybe on-demand, when syndicating?)
                if (!empty($inreplyto)) {

                    if (is_array($inreplyto)) {
                        foreach ($inreplyto as $inreplytourl) {
                            if (!empty($inreplytourl)) {
                                $this->syndicatedto = \Idno\Core\Webmention::addSyndicatedReplyTargets($inreplytourl, $this->syndicatedto);
                            }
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
                            \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
                        }

                        return true;
                    }
                }
            } else {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('You can\'t save an empty status update.'));
            }

            return false;

        }

        /**
         * Tells the sites this post linked to that it is gone, when it announced mentions.
         */
        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            }
        }

    }

}
