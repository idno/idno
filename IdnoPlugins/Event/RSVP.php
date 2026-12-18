<?php

namespace IdnoPlugins\Event {

    #[\Idno\Storage\Attribute\AsEntity('rsvp')]
    class RSVP extends \Idno\Common\Entity
    {

        function getTitle()
        {
            if (!empty($this->body)) {
                return ucfirst($this->rsvp) . ': ' . $this->body;
            }
            return '';
        }

        function getDescription()
        {
            // This is HTML that feeds and other sites are given. The text, the answer and
            // the address of the event are as the member typed them (RSVPs stored before
            // they were checked on saving are not rewritten), so clean and escape them here.
            $body = \Idno\Core\Idno::site()->template()->sanitize_html((string) $this->body);
            foreach ($this->getEventURLs() as $inreplyto) {
                $body = '<a href="' . htmlspecialchars($inreplyto) . '" class="u-in-reply-to"></a>' . $body;
            }
            if (!empty($this->rsvp)) {
                $body = '<data class="p-rsvp" value="' . htmlspecialchars((string) $this->rsvp) . '">' . $body . '</data>';
            }
            return $body;
        }

        /**
         * The address of the event this RSVP answers, as a list.
         *
         * It is stored as one string, but an RSVP saved by an earlier version can hold
         * a list of addresses (asking for getReplyToURLs() used to turn it into one, and
         * the next save stored that). Only http and https addresses are returned.
         *
         * @return string[]
         */
        function getEventURLs()
        {
            $urls = [];
            foreach ((array) $this->inreplyto as $url) {
                $url = \Idno\Core\UrlValidator::httpUrl($url);
                if ($url !== '') {
                    $urls[] = $url;
                }
            }

            return $urls;
        }

        function getURL()
        {
            // If we have a URL override, use it
            if (!empty($this->url)) {
                return $this->url;
            }

            if (!empty($this->canonical)) {
                return $this->canonical;
            }
            if (!($this->getSlug()) && ($this->getID())) {
                return \Idno\Core\Idno::site()->config()->url . 'rsvp/' . $this->getID() . '/';
            } else {
                return parent::getURL();
            }
        }

        /**
         * Event objects have type 'article'
         * @return 'article'
         */
        function getActivityStreamsObjectType()
        {
            return 'rsvp';
        }

        /**
         * An RSVP is not written to the member's AT Protocol account.
         */
        function asAtProtoSource(array $source): ?array
        {
            return null;
        }

        /**
         * An RSVP goes to other servers as a note that says the answer and then what the member wrote, in reply to the event.
         */
        function asActivityPubObject(array $object): ?array
        {
            $language = \Idno\Core\Idno::site()->language();
            $answers  = ['yes' => $language->_('Yes:'), 'no' => $language->_('No:'), 'maybe' => $language->_('Maybe:')];
            $answer   = $answers[strtolower((string) $this->rsvp)] ?? $language->_('RSVP:');
            $object['content'] = '<p><strong>' . htmlspecialchars($answer, ENT_QUOTES) . '</strong></p>' . (string) ($object['content'] ?? '');

            return $object;
        }

        /**
         * Event objects show up as h-event in a Microformats stream
         * @return string
         */
        function getMicroformats2ObjectType()
        {
            return 'h-entry';
        }

        function getMetadataForFeed()
        {
            return array(
                'type' => 'rsvp',
                'rsvp' => $this->rsvp,
                'in-reply-to' => $this->inreplyto
            );
        }

        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            $rsvp = \Idno\Core\Idno::site()->currentPage()->getTextInput('rsvp');
            $access = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            // What the member chose and typed is in the post even when it cannot be saved (no answer), so the form drawn again shows it
            $this->body = \Idno\Core\Idno::site()->template()->sanitize_html((string) $body);
            // The address of the event is printed as a link: only an http or https one is kept
            $this->inreplyto = \Idno\Core\UrlValidator::httpUrl(\Idno\Core\Idno::site()->currentPage()->getTextInput('inreplyto'));
            $this->setAccessFromRequest($access);
            if (!empty($rsvp)) {
                $rsvp = strtolower($rsvp);
                if ($rsvp != 'yes' && $rsvp != 'maybe') {
                    $rsvp = 'no';
                }
                $this->rsvp = $rsvp;
                if ($this->publish($new)) {
                    if ($access == 'PUBLIC') {
                        \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
                    }
                    \Idno\Core\Idno::site()->session()->addMessage(\Idno\Core\Idno::site()->language()->_('Your RSVP was saved.'));
                    return true;
                }
            } else {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Choose whether you\'re going before saving your RSVP.'));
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
