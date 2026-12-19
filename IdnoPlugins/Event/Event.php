<?php

namespace IdnoPlugins\Event {

    /**
     * An event: something that happens at a time and a place, with a description.
     *
     * The stored fields that matter are `title`, `body` (the description, as sanitized HTML, which is
     * required), `summary` (a short line), `location` (the place, as text), `starttime` and `endtime`
     * (as the member typed them, read in `timezone`), and `timezone` (a time zone name such as
     * `Europe/London`, or an empty string when none was given or the name is not a real one).
     *
     * Other servers get it as an ActivityPub `Event`. It is not written to AT Protocol.
     */
    #[\Idno\Storage\Attribute\AsEntity('event')]
    class Event extends \Idno\Common\Entity
    {

        /**
         * The event's name, or "Untitled" when it has none.
         */
        function getTitle()
        {
            if (empty($this->title)) return \Idno\Core\Idno::site()->language()->_('Untitled');
            return $this->title;
        }

        /**
         * The description of the event as HTML, or an empty string.
         */
        function getDescription()
        {
            if (!empty($this->body)) return $this->body;
            return '';
        }

        /**
         * The address of the event: an address set on it, its canonical one, or `/event/<id>/<title>` on this site.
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
                return \Idno\Core\Idno::site()->config()->url . 'event/' . $this->getID() . '/' . $this->getPrettyURLTitle();
            } else {
                return parent::getURL();
            }
        }

        /**
         * An event is an `event` in the activity stream.
         * @return string
         */
        function getActivityStreamsObjectType()
        {
            return 'event';
        }

        /**
         * An event is not written to the member's AT Protocol account.
         */
        function asAtProtoSource(array $source): ?array
        {
            return null;
        }

        /**
         * An event goes to other servers as an Event with its name, its start and end, its place and its description.
         */
        function asActivityPubObject(array $object): ?array
        {
            $object['type'] = 'Event';
            $object['name'] = (string) $this->title;
            if (!empty($this->summary)) {
                $object['summary'] = htmlspecialchars((string) $this->summary, ENT_QUOTES);
            }
            foreach (['startTime' => $this->startsAt(), 'endTime' => $this->endsAt()] as $key => $time) {
                if ($time !== null) {
                    $object[$key] = $time->format(\DateTime::RFC3339);
                }
            }
            if (!empty($this->location) && is_string($this->location)) {
                $object['location'] = ['type' => 'Place', 'name' => $this->location];
            }

            return $object;
        }

        /**
         * When the event starts: the time its author typed, read in the event's time zone (the site's when the event has none
         * or names one that does not exist). Null when there is no time or it cannot be read.
         */
        function startsAt(): ?\DateTimeImmutable
        {
            return $this->timeInItsZone($this->starttime);
        }

        /**
         * When the event ends, read as startsAt() reads the start.
         */
        function endsAt(): ?\DateTimeImmutable
        {
            return $this->timeInItsZone($this->endtime);
        }

        private function timeInItsZone(mixed $time): ?\DateTimeImmutable
        {
            if (!is_string($time) || trim($time) === '') {
                return null;
            }
            try {
                $zone = new \DateTimeZone(!empty($this->timezone) ? (string) $this->timezone : date_default_timezone_get());
            } catch (\Exception $e) {
                $zone = new \DateTimeZone(date_default_timezone_get());
            }
            try {
                return new \DateTimeImmutable(trim($time), $zone);
            } catch (\Exception $e) {
                return null;
            }
        }

        /**
         * An event is an `h-event` in microformats.
         * @return string
         */
        function getMicroformats2ObjectType()
        {
            return 'h-event';
        }

        /**
         * Reads the event from the request and saves it.
         *
         * Returns true when the event was saved or published, and false, with an error message for the
         * member, when there is no description. Whatever the member typed stays on the object, so the form
         * is drawn again with it. A public event is announced to the sites it links to by webmention.
         */
        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            // What the member chose and typed is in the post even when it cannot be saved (no description), so the form drawn again shows it
            $this->body = \Idno\Core\Idno::site()->template()->sanitize_html((string) $body);
            $this->title = \Idno\Core\Idno::site()->currentPage()->getTextInput('title');
            $this->summary = \Idno\Core\Idno::site()->currentPage()->getTextInput('summary');
            $this->location = \Idno\Core\Idno::site()->currentPage()->getTextInput('location');
            $this->starttime = \Idno\Core\Idno::site()->currentPage()->getTextInput('starttime');
            $this->endtime = \Idno\Core\Idno::site()->currentPage()->getTextInput('endtime');
            $timezone = \Idno\Core\Idno::site()->currentPage()->getTextInput('timezone');
            // Only a time zone that exists is kept
            $this->timezone = in_array($timezone, timezone_identifiers_list(\DateTimeZone::ALL_WITH_BC), true) ? $timezone : '';
            $access = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            $this->setAccessFromRequest($access);

            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }

            if (!empty($body)) {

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
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Add a description before saving your event.'));
            }
            return false;

        }

        /**
         * Tells the sites this event linked to that it is gone, when it announced mentions.
         */
        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
            }
        }

    }

}

