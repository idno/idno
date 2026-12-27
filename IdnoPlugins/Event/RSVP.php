<?php

namespace IdnoPlugins\Event {

    /**
     * An RSVP: a reply to an event that says whether the author is going.
     *
     * The stored fields that matter are `rsvp` (`yes`, `no` or `maybe`), `inreplyto` (the address of the
     * event, which may be on another site), and `body` (an optional note, as sanitized HTML). It is
     * marked up as an `h-entry` that is an `u-in-reply-to` the event and carries a `p-rsvp`.
     *
     * Other servers get it as a note that starts with the answer. It is not written to AT Protocol.
     */
    #[\Idno\Storage\Attribute\AsEntity('rsvp')]
    class RSVP extends \Idno\Common\Entity
    {

        /**
         * The answer and the note, such as "Yes: See you there", or an empty string when there is no note.
         *
         * @return string The answer and the note, or an empty string when there is no note
         */
        function getTitle()
        {
            if (!empty($this->body)) {
                return ucfirst($this->rsvp) . ': ' . $this->body;
            }
            return '';
        }

        /**
         * The RSVP as HTML for feeds and other sites: the note, wrapped in a `p-rsvp` element with a link to the event as `u-in-reply-to`.
         *
         * @return string HTML for the RSVP
         */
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
         * @return string[] The http and https addresses of the event, empty when it has none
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

        /**
         * The address of the RSVP: an address set on it, its canonical one, or `/rsvp/<id>/` on this site.
         *
         * @return string The address of the RSVP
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
            if (!($this->getSlug()) && ($this->getID())) {
                return \Idno\Core\Idno::site()->config()->url . 'rsvp/' . $this->getID() . '/';
            } else {
                return parent::getURL();
            }
        }

        /**
         * An RSVP is an `rsvp` in the activity stream.
         *
         * @return string Always `rsvp`
         */
        function getActivityStreamsObjectType()
        {
            return 'rsvp';
        }

        /**
         * An RSVP is written to the member's AT Protocol account as an RSVP of the shared community lexicon (`community.lexicon.calendar.rsvp`): the
         * answer, pointing at the record of the event. That record is found for an event of this site; an RSVP to an event elsewhere, or with an
         * answer the lexicon has no word for, is not written.
         *
         * @param array<string, mixed> $source What the site writes for any post
         * @return array<string, mixed>|null The record to write (the `community.lexicon.calendar.rsvp` collection), or null when the RSVP is not written to the account
         */
        function asAtProtoSource(array $source): ?array
        {
            $status = ['yes' => 'going', 'maybe' => 'interested', 'no' => 'notgoing'][strtolower(trim((string) $this->rsvp))] ?? null;
            $event = $this->getEventURLs()[0] ?? null;
            if ($status === null || $event === null || !\Idno\Core\Webmention::isOwnAddress($event)) {
                return null;
            }

            return [
                'kind'       => 'record',
                'collection' => 'community.lexicon.calendar.rsvp',
                'record'     => ['status' => 'community.lexicon.calendar.rsvp#' . $status],
                'refs'       => ['subject' => $event],
            ] + $source;
        }

        /**
         * An RSVP goes to other servers as a note that says the answer and then what the member wrote, in reply to the event.
         *
         * @param array<string, mixed> $object What the site sends for any post
         * @return array<string, mixed>|null The object to send: the post's with the answer put in front of its content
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
         * An RSVP is an `h-entry` in microformats (a reply), not an `h-event`.
         *
         * @return string Always `h-entry`
         */
        function getMicroformats2ObjectType()
        {
            return 'h-entry';
        }

        /**
         * The answer and the event it answers, as feed items carry them.
         *
         * @return array<string, mixed> The metadata for a feed item: `type` (`rsvp`), `rsvp` (the answer) and `in-reply-to` (the event's address)
         */
        function getMetadataForFeed()
        {
            return array(
                'type' => 'rsvp',
                'rsvp' => $this->rsvp,
                'in-reply-to' => $this->inreplyto
            );
        }

        /**
         * Reads the RSVP from the request and saves it.
         *
         * Returns true when it was published, and false, with an error message for the member, when no
         * answer was chosen. Any answer other than yes or maybe is stored as no. A public RSVP is announced
         * to the event's site by webmention.
         *
         * @return bool True when the RSVP was published, false when no answer was chosen or it could not be published
         */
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
                    } else {
                        // an answer that is not public is still listed on an event of this site that has the same readers; no other site is told
                        \Idno\Core\Webmention::recordLocalResponses($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
                    }
                    \Idno\Core\Idno::site()->session()->addMessage(\Idno\Core\Idno::site()->language()->_('Your RSVP was saved.'));
                    return true;
                }
            } else {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Choose whether you\'re going before saving your RSVP.'));
            }
            return false;

        }

        /**
         * An RSVP is an answer to its event.
         *
         * @return array<string, list<string>> `in-reply-to` with the event's addresses and `rsvp` with the answer
         */
        function responseProperties(): array
        {
            return ['in-reply-to' => $this->getEventURLs(), 'rsvp' => [(string) $this->rsvp]];
        }

        /**
         * Tells the site of the event that this RSVP is gone, when it announced mentions.
         */
        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            } else {
                \Idno\Core\Webmention::recordLocalResponses($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            }
        }

    }

}
