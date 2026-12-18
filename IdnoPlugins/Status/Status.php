<?php

namespace IdnoPlugins\Status {

    #[\Idno\Storage\Attribute\AsEntity('status')]
    class Status extends \Idno\Common\Entity
    {

        function getTitle()
        {
            $title = trim($this->getShortDescription(7));
            if (empty($title)) {
                $title = \Idno\Core\Idno::site()->language()->_('Status update');
            } else if ($title != trim($this->getShortDescription())) $title .= ' ...';

            return $title;
        }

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
         * Status objects have type 'note'
         * @return 'note'
         */
        function getActivityStreamsObjectType()
        {
            return 'note';
        }

        /**
         * A status update is written to the member's AT Protocol account as its text, with the addresses it replies to.
         */
        function asAtProtoSource(array $source): ?array
        {
            $source['kind']     = 'status';
            $source['text']     = is_string($this->body) ? $this->body : '';
            $source['reply_to'] = array_values((array) $this->inreplyto);

            return $source;
        }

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
         * Saves changes to this object based on user input
         * @return true|false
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

        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            }
        }

    }

}
