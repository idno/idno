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
         *
         * @return string The title, or "Untitled"
         */
        function getTitle()
        {
            if (empty($this->title)) return \Idno\Core\Idno::site()->language()->_('Untitled');
            return $this->title;
        }

        /**
         * The description of the event as HTML, or an empty string.
         *
         * @return string The body as sanitized HTML, or an empty string
         */
        function getDescription()
        {
            if (!empty($this->body)) return $this->body;
            return '';
        }

        /**
         * The address of the event: an address set on it, its canonical one, or `/event/<id>/<title>` on this site.
         *
         * @return string The address of the event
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
         *
         * @return string Always `event`
         */
        function getActivityStreamsObjectType()
        {
            return 'event';
        }

        /**
         * An event is written to the member's AT Protocol account as a calendar event of the shared community lexicon
         * (`community.lexicon.calendar.event`), which calendar apps there read: its name, what it is about, its start and end, and its page. A
         * place that is a web address makes it a virtual event at that address; a place in words (the lexicon's address needs a country) is
         * written as a link to the event's page that is named by the place. An event with no name is not written.
         *
         * @param  array $source What the site writes for any post ('url' and 'created_at' are read)
         * @return array|null The calendar event record to write, with the rest of $source; null for an event with no name
         */
        function asAtProtoSource(array $source): ?array
        {
            $plain = static fn (mixed $text): string => is_string($text)
                ? trim((string) preg_replace('/[ \t]+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';
            // (the name is stored as plain text: a "<" in it is a character, not markup)
            $name = is_string($this->title) ? trim((string) preg_replace('/\s+/u', ' ', $this->title)) : '';
            if ($name === '') {
                return null;
            }
            $record = [
                'name'      => $name,
                'createdAt' => (string) $source['created_at'],
                'status'    => 'community.lexicon.calendar.event#scheduled',
                'uris'      => [['uri' => (string) $source['url'], 'name' => $name]],
            ];
            $description = trim($plain($this->summary) . "\n\n" . $plain($this->body));
            if ($description !== '') {
                $record['description'] = $description;
            }
            foreach (['startsAt' => $this->startsAt(), 'endsAt' => $this->endsAt()] as $field => $time) {
                if ($time !== null) {
                    $record[$field] = $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.000\Z');
                }
            }
            $place = is_string($this->location) ? \Idno\Core\UrlValidator::httpUrl(trim($this->location)) : '';
            if ($place !== '') {
                $record['mode'] = 'community.lexicon.calendar.event#virtual';
                $record['locations'] = [['$type' => 'community.lexicon.calendar.event#uri', 'uri' => $place]];
            } elseif ($plain($this->location) !== '') {
                // A place in words: the lexicon's address needs a country, so the place is the name of a link, and the link is the event's page
                $record['mode'] = 'community.lexicon.calendar.event#inperson';
                $record['locations'] = [['$type' => 'community.lexicon.calendar.event#uri', 'uri' => (string) $source['url'], 'name' => $plain($this->location)]];
            }

            return ['kind' => 'record', 'collection' => 'community.lexicon.calendar.event', 'record' => $record] + $source;
        }

        /**
         * An event goes to other servers as an Event with its name, its start and end, its place and its description.
         *
         * @param  array $object What the site sends for any post
         * @return array|null The object, as an Event; never null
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
         *
         * @return \DateTimeImmutable|null The start, or null
         */
        function startsAt(): ?\DateTimeImmutable
        {
            return $this->timeInItsZone($this->starttime);
        }

        /**
         * When the event ends, read as startsAt() reads the start.
         *
         * @return \DateTimeImmutable|null The end, or null when there is none or it cannot be read
         */
        function endsAt(): ?\DateTimeImmutable
        {
            return $this->timeInItsZone($this->endtime);
        }

        /** Reads a stored time as a moment in the event's own time zone (the site's when it has none); null when it is empty or cannot be read. */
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
         * When the event ends for a calendar: its end, or an hour after its start when it has none (or one that is not after the start).
         * Null when the event has no start.
         *
         * @return \DateTimeImmutable|null The end, or null when the event has no start
         */
        function calendarEnd(): ?\DateTimeImmutable
        {
            $start = $this->startsAt();
            if ($start === null) {
                return null;
            }
            $end = $this->endsAt();

            return $end !== null && $end > $start ? $end : $start->modify('+1 hour');
        }

        /**
         * What a calendar is told about the event besides its name, time and place: the summary, then the event's address.
         *
         * @return string The summary as plain text, then the address of the event
         */
        private function calendarDetails(): string
        {
            $summary = is_string($this->summary) ? trim(strip_tags($this->summary)) : '';

            return ($summary !== '' ? $summary . "\n\n" : '') . $this->getURL();
        }

        /**
         * The addresses that add the event to a calendar on the web, by service (`google`, `outlook`, `office365`, `yahoo`).
         * Empty when the event has no start.
         *
         * @return array<string, string> The address that adds the event to each service's calendar, by service name; empty when the event has no start
         */
        function calendarLinks(): array
        {
            $start = $this->startsAt();
            $end = $this->calendarEnd();
            if ($start === null || $end === null) {
                return [];
            }
            $utc = new \DateTimeZone('UTC');
            $compact = [$start->setTimezone($utc)->format('Ymd\THis\Z'), $end->setTimezone($utc)->format('Ymd\THis\Z')];
            $dashed = [$start->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'), $end->setTimezone($utc)->format('Y-m-d\TH:i:s\Z')];
            $title = trim(strip_tags((string) $this->getTitle()));
            $place = is_string($this->location) ? trim(strip_tags($this->location)) : '';
            $details = $this->calendarDetails();
            $outlook = http_build_query(['rru' => 'addevent', 'subject' => $title, 'startdt' => $dashed[0], 'enddt' => $dashed[1], 'body' => $details, 'location' => $place], '', '&', PHP_QUERY_RFC3986);

            return [
                'google' => 'https://calendar.google.com/calendar/render?' . http_build_query(['action' => 'TEMPLATE', 'text' => $title, 'dates' => $compact[0] . '/' . $compact[1], 'details' => $details, 'location' => $place], '', '&', PHP_QUERY_RFC3986),
                'outlook' => 'https://outlook.live.com/calendar/0/action/compose?' . $outlook,
                'office365' => 'https://outlook.office.com/calendar/0/action/compose?' . $outlook,
                'yahoo' => 'https://calendar.yahoo.com/?' . http_build_query(['v' => '60', 'title' => $title, 'st' => $compact[0], 'et' => $compact[1], 'desc' => $details, 'in_loc' => $place], '', '&', PHP_QUERY_RFC3986),
            ];
        }

        /**
         * The event as an iCalendar file (RFC 5545), for Apple Calendar and any other calendar that opens one. Null when the event has no start.
         *
         * @return string|null The iCalendar text, or null when the event has no start
         */
        function asICalendar(): ?string
        {
            $start = $this->startsAt();
            $end = $this->calendarEnd();
            if ($start === null || $end === null) {
                return null;
            }
            $utc = new \DateTimeZone('UTC');
            $text = static fn (string $value): string => str_replace(["\\", ';', ',', "\r\n", "\n", "\r"], ["\\\\", '\;', '\\,', '\\n', '\\n', '\\n'], $value);
            $host = (string) parse_url($this->getURL(), PHP_URL_HOST);
            $lines = [
                'BEGIN:VCALENDAR',
                'VERSION:2.0',
                'PRODID:-//Idno//Event//EN',
                'CALSCALE:GREGORIAN',
                'METHOD:PUBLISH',
                'BEGIN:VEVENT',
                'UID:' . $text((string) $this->getID() . '@' . $host),
                'DTSTAMP:' . (new \DateTimeImmutable('@' . (int) ($this->updated ?: $this->created ?: time())))->format('Ymd\THis\Z'),
                'DTSTART:' . $start->setTimezone($utc)->format('Ymd\THis\Z'),
                'DTEND:' . $end->setTimezone($utc)->format('Ymd\THis\Z'),
                'SUMMARY:' . $text(trim(strip_tags((string) $this->getTitle()))),
            ];
            if (is_string($this->location) && trim(strip_tags($this->location)) !== '') {
                $lines[] = 'LOCATION:' . $text(trim(strip_tags($this->location)));
            }
            $lines[] = 'DESCRIPTION:' . $text($this->calendarDetails());
            $lines[] = 'URL:' . $this->getURL();
            $lines[] = 'END:VEVENT';
            $lines[] = 'END:VCALENDAR';
            // A line is at most 75 octets: a longer one goes on, on lines that start with a space, cut between characters
            $folded = [];
            foreach ($lines as $line) {
                $limit = 75;
                while (strlen($line) > $limit) {
                    $piece = mb_strcut($line, 0, $limit, 'UTF-8');
                    $folded[] = $piece;
                    $line = ' ' . substr($line, strlen($piece));
                }
                $folded[] = $line;
            }

            return implode("\r\n", $folded) . "\r\n";
        }

        /**
         * The RSVP a member has made to this event on this site, the newest when there are several; null for no member or no RSVP.
         *
         * @param  mixed $user The member whose RSVP is wanted; anything that is not a User gives null
         * @return RSVP|null The member's newest RSVP, or null
         */
        function rsvpOf(mixed $user): ?RSVP
        {
            if (!$user instanceof \Idno\Entities\User || !$this->getID()) {
                return null;
            }
            $found = RSVP::get(['owner' => $user->getID(), 'inreplyto' => $this->getURL()], [], 1);
            $rsvp = is_array($found) ? reset($found) : null;

            return $rsvp instanceof RSVP ? $rsvp : null;
        }

        /**
         * An event is an `h-event` in microformats.
         *
         * @return string Always `h-event`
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
         *
         * @return bool True when the event was saved or published; false when there is no description or the save failed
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

