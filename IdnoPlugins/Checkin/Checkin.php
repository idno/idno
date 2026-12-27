<?php

namespace IdnoPlugins\Checkin {

    /**
     * A check-in: a post that says where its author is.
     *
     * The stored fields that matter are `lat` and `long` (decimal numbers as text), `placename` and
     * `address` (what the member typed or the map filled in), `body` (the optional text, as sanitized
     * HTML), `tags`, and `anonymity` (`'Yes'` when the member asked to protect the location for 24 hours,
     * otherwise false). Do not read those four location fields directly when you draw or send a
     * check-in: ask `locationFor()` or the helpers built on it (`location()`, `lat()`, `long()`), which
     * decide what a given viewer may be told.
     *
     * Example: `$checkin->locationFor($user)['placename']` is the place name a member sees, and
     * `$checkin->locationFor()['placename']` is what a visitor sees (empty while the location is protected).
     */
    #[\Idno\Storage\Attribute\AsEntity('checkin')]
    class Checkin extends \Idno\Common\Entity
        implements \Idno\Common\JSONLDSerialisable
    {

        /// How long the location of a check-in is protected for, in seconds
        const PROTECTED_FOR = 86400;

        /// The decimal places of a position that a viewer who may not see the exact one is given (about a kilometre)
        const VAGUE_DECIMALS = 2;

        /**
         * The title for whoever is signed in for this request
         *
         * @return string "Checked into" and the place name, or "somewhere nearby" when this viewer may not be told it
         */
        function getTitle()
        {
            return $this->titleFor($this->location());
        }

        /**
         * The title for a visitor who is not signed in: the one for the check-in's address, the one
         * that is stored (which search looks in) and for anything sent to another server.
         *
         * @return string "Checked into" and the public place name, or "somewhere nearby"
         */
        function getPublicTitle()
        {
            return $this->titleFor($this->publicLocation());
        }

        /**
         * @param  array $location What locationFor() returned for the reader
         * @return string "Checked into" and the place name in $location, or "somewhere nearby" when it has none
         */
        protected function titleFor(array $location)
        {
            return \Idno\Core\Idno::site()->language()->_('Checked into %s', [
                $location['placename'] !== '' ? $location['placename'] : \Idno\Core\Idno::site()->language()->_('somewhere nearby')
            ]);
        }

        /**
         * The text the author wrote with the check-in, or a single space when there is none.
         *
         * @return string The body as sanitized HTML, or a single space
         */
        function getDescription()
        {
            if (empty($this->body)) {
                return ' ';
            }
            return $this->body;
        }

        /**
         * The location of this check-in as the feed items carry it, with the exact position only for viewers who may see it.
         *
         * @return array<string, mixed> The type `checkin`, and the latitude, longitude, place name and address this viewer may be told
         */
        function getMetadataForFeed()
        {
            $location = $this->location();

            return array(
                'type' => 'checkin',
                'latitude' => $location['latitude'],
                'longitude' => $location['longitude'],
                'placename' => $location['placename'],
                'address' => $location['address']
            );
        }

        /**
         * A check-in is a `place` in the activity stream.
         *
         * @return string Always `place`
         */
        function getActivityStreamsObjectType()
        {
            return 'place';
        }

        /**
         * A check-in is written to the member's AT Protocol account as a record of Idno's own lexicon (`co.idno.feed.checkin`): what the member
         * wrote, the page, and the place as a visitor may be told it (publicLocation()), so a protected location is written without its name and
         * address and with the inexact position. The position is a location of the shared community lexicon.
         *
         * @param  array $source What the site writes for any post ('url', 'created_at', 'tags' and the rest)
         * @return array|null The `record` to write, with a `changes_at` time while the location is protected, and the rest of $source; never null
         */
        function asAtProtoSource(array $source): ?array
        {
            $location = $this->publicLocation();
            $record = ['url' => (string) $source['url'], 'createdAt' => (string) $source['created_at']];
            $text = is_string($this->body) ? trim(html_entity_decode(strip_tags($this->body), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
            if ($text !== '') {
                // the lexicon's limit, the same as a status update's
                $record['text'] = mb_substr($text, 0, 10000);
            }
            if ($location['latitude'] !== null && $location['longitude'] !== null) {
                $record['location'] = [
                    '$type'     => 'community.lexicon.location.geo',
                    'latitude'  => (string) $location['latitude'],
                    'longitude' => (string) $location['longitude'],
                ] + ($location['placename'] !== '' ? ['name' => mb_substr($location['placename'], 0, 300)] : []);
            }
            if ($location['address'] !== '') {
                $record['address'] = mb_substr($location['address'], 0, 300);
            }
            if (!empty($source['tags'])) {
                $record['tags'] = array_slice(array_values((array) $source['tags']), 0, 50);
            }

            $answer = ['kind' => 'record', 'collection' => 'co.idno.feed.checkin', 'record' => $record];
            // A protected place is told when the protection ends: the record is written again then
            if ($this->isLocationProtected() && !empty($this->created)) {
                $answer['changes_at'] = (is_numeric($this->created) ? (int) $this->created : (int) strtotime((string) $this->created)) + self::PROTECTED_FOR;
            }

            return $answer + $source;
        }

        /**
         * A check-in goes to other servers as its title ("Checked into ...") and what the member wrote. The title is the public one, so
         * a place that is kept from visitors is not named here either (the location itself is the generic object's, from publicLocation()).
         *
         * @param  array $object What the site sends for any post
         * @return array|null The object, with the title put before its content; never null
         */
        function asActivityPubObject(array $object): ?array
        {
            $object['content'] = '<p>' . htmlspecialchars($this->getPublicTitle(), ENT_QUOTES) . '</p>' . (string) ($object['content'] ?? '');

            return $object;
        }

        /**
         * Whether the author asked to protect the location. See `isLocationProtected()` for whether the protection is still running.
         *
         * @return bool True when the author asked for protection
         */
        function isAnonymous() : bool
        {
            return $this->anonymity == 'Yes';
        }

        /**
         * Is the location of this check-in being kept from visitors now? It is when its
         * author asked for that ("Protect my location for 24 hours") and the check-in is less
         * than 24 hours old. This says nothing about who is asking: see locationFor().
         *
         * @return bool True while the protection is running
         */
        function isLocationProtected() : bool
        {
            if (!$this->isAnonymous()) {
                return false;
            }
            // A check-in that has not been saved yet is made now
            if (empty($this->created)) {
                return true;
            }
            $created = is_numeric($this->created) ? (int) $this->created : (int) strtotime((string) $this->created);

            return $created >= time() - self::PROTECTED_FOR;
        }

        /**
         * The page of a check-in whose location was protected changes when the protection ends, with no save: from then on a visitor is told the place.
         *
         * @return int The time of the last change as a Unix timestamp, or when the protection ends if that is later
         */
        function lastChangedAt(): int
        {
            $changed = parent::lastChangedAt();
            if ($this->isAnonymous() && !empty($this->created) && !$this->isLocationProtected()) {
                $created = is_numeric($this->created) ? (int) $this->created : (int) strtotime((string) $this->created);
                $changed = max($changed, $created + self::PROTECTED_FOR);
            }

            return $changed;
        }

        /**
         * What a viewer may be told about where this check-in was made. This is the one rule
         * for every form of a check-in: its title and address, its templates, feeds, JSON, KML,
         * Markdown and what other servers get. Nothing else reads lat, long, placename or
         * address, but the edit form.
         *
         * While the location is protected (isLocationProtected()), a viewer who is not signed
         * in, and so any other server, gets no place name, no address, and a position that is
         * off by up to about a kilometre and the same every time it is asked for. A member who
         * is signed in gets everything, as everybody does once the protection is over.
         *
         * @param  \Idno\Entities\User|null $viewer A member, or null for a visitor who is not signed in
         * @return array 'precise', 'latitude', 'longitude' (floats, or null), 'placename', 'address' (strings)
         */
        function locationFor($viewer = null): array
        {
            $latitude  = self::isCoordinate($this->lat, 90) ? (float) $this->lat : null;
            $longitude = self::isCoordinate($this->long, 180) ? (float) $this->long : null;

            if ($this->isLocationProtected() && !($viewer instanceof \Idno\Entities\User)) {
                return [
                    'precise'   => false,
                    'latitude'  => $latitude === null ? null : $this->reducePrecision($latitude),
                    'longitude' => $longitude === null ? null : $this->reducePrecision($longitude),
                    'placename' => '',
                    'address'   => '',
                ];
            }

            return [
                'precise'   => true,
                'latitude'  => $latitude,
                'longitude' => $longitude,
                'placename' => is_string($this->placename) ? $this->placename : '',
                'address'   => is_string($this->address) ? $this->address : '',
            ];
        }

        /**
         * Make a latitude or a longitude inexact. The result depends on nothing but the value:
         * it was once a random one for each request, and the average of enough requests was
         * the exact position.
         *
         * @param  float $location A latitude or a longitude in degrees
         * @return float The value rounded to a coarse grid, and never the exact one
         */
        protected function reducePrecision(float $location) : float
        {
            $vague = round($location, self::VAGUE_DECIMALS);
            if ($vague === $location) {
                // Never the exact position, not even for a place that lies on the grid
                $vague += 10 ** -self::VAGUE_DECIMALS / 2;
            }

            return $vague;
        }

        /**
         * May whoever is signed in for this request see where exactly this check-in was made?
         *
         * @return bool True when this viewer may be told the exact position
         */
        function canSeePreciseLocation() : bool
        {
            return $this->location()['precise'];
        }

        /**
         * Whether a stored latitude or longitude is a number in range (`$limit`: 90 for a latitude, 180 for a longitude): one that is not (a value a member or
         * another site sent with the check-in, or an old record's) is no coordinate, so that the map script of the post can only ever hold a position.
         *
         * @param mixed $value The stored value
         * @param float $limit The largest absolute value: 90 for a latitude, 180 for a longitude
         *
         * @return bool True when the value is a finite number within the limit
         */
        private static function isCoordinate($value, float $limit) : bool
        {
            return $value !== null && $value !== '' && $value !== false && is_numeric($value) && is_finite((float) $value) && abs((float) $value) <= $limit;
        }

        /**
         * A latitude or longitude as a plain decimal number ("51.5033", "-0.1195", "0"), or null when it is none: a number in range, which may be written in
         * any form PHP reads as one (a Micropub client's float arrives as text such as "1.0E-5" or with many decimals), is stored as the number it is, to at
         * most 15 decimals. Words, degrees and minutes, hexadecimal and a value out of range are none.
         *
         * @param string $value The text to read as a coordinate
         * @param float  $limit The largest absolute value: 90 for a latitude, 180 for a longitude
         *
         * @return string|null The plain decimal number, or null when the text is not a coordinate in range
         */
        public static function plainCoordinate(string $value, float $limit) : ?string
        {
            $value = trim($value);
            if ($value === '' || !is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > $limit) {
                return null;
            }
            if (preg_match('~\A[+-]?(\d+)(?:\.(\d+))?\z~', $value, $m) === 1) {
                // already a plain decimal: kept as typed (a float's own text would show its binary rounding), cut to 15 decimals
                $plain = ltrim($value, '+');
                $plain = isset($m[2]) ? substr($plain, 0, strlen($plain) - strlen($m[2])) . substr($m[2], 0, 15) : $plain;
                if (str_contains($plain, '.')) {
                    $plain = rtrim(rtrim($plain, '0'), '.');
                }
            } else {
                $plain = rtrim(rtrim(sprintf('%.15F', (float) $value), '0'), '.');
            }

            return $plain === '' || $plain === '-0' ? '0' : $plain;
        }

        /**
         * Whether what a member typed is a position: a latitude from -90 to 90 and a longitude from -180 to 180, each a number (see `plainCoordinate()`).
         *
         * @param string $latitude  The latitude as typed
         * @param string $longitude The longitude as typed
         *
         * @return bool True when both are coordinates in range
         */
        public static function isPosition(string $latitude, string $longitude) : bool
        {
            return self::plainCoordinate($latitude, 90) !== null && self::plainCoordinate($longitude, 180) !== null;
        }

        /**
         * The latitude this viewer may be told, as a float, or null when the check-in has none.
         *
         * @return float|null The latitude in degrees, or null
         */
        function lat() : ?float
        {
            return $this->location()['latitude'];
        }

        /**
         * The longitude this viewer may be told, as a float, or null when the check-in has none.
         *
         * @return float|null The longitude in degrees, or null
         */
        function long() : ?float
        {
            return $this->location()['longitude'];
        }

        /**
         * The post as JSON, with the latitude and longitude this viewer may be told added as text.
         *
         * @return array<string, mixed> The post's JSON values with `latitude` and `longitude` added; an empty string for a position the viewer has none of
         */
        function jsonSerialize(): mixed
        {
            $object = parent::jsonSerialize();

            $object['latitude'] = (string)$this->lat();
            $object['longitude'] = (string)$this->long();

            return $object;
        }

        /**
         * Saves changes to this object based on user input
         * @return bool True when the check-in was saved or published; false when the position is not valid, there is no place or position,
         *              or the save failed
         */
        function saveDataFromInput()
        {

            if (empty($this->_id)) {
                $new = true;
            } else {
                $new = false;
            }
            $body         = \Idno\Core\Idno::site()->currentPage()->getTextInput('body');
            $tags         = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $lat          = trim(\Idno\Core\Idno::site()->currentPage()->getTextInput('lat'));
            $long         = trim(\Idno\Core\Idno::site()->currentPage()->getTextInput('long'));
            $user_address = \Idno\Core\Idno::site()->currentPage()->getTextInput('user_address');
            $placename    = \Idno\Core\Idno::site()->currentPage()->getTextInput('placename');
            $tags         = \Idno\Core\Tags::clean(\Idno\Core\Idno::site()->currentPage()->getInput('tags'));
            $access       = \Idno\Core\Idno::site()->currentPage()->getInput('access');
            $anonymity       = \Idno\Core\Idno::site()->currentPage()->getTextInput('anonymity');

            if ($time = \Idno\Core\Idno::site()->currentPage()->getTextInput('created')) {
                if ($time = strtotime($time)) {
                    $this->created = $time;
                }
            }

            // What the member chose and typed is in the post even when it cannot be saved (no position), so the form drawn again shows it
            // (a position is stored as a plain decimal number: "1.0E-5" from a client is 0.00001)
            $this->lat       = self::plainCoordinate($lat, 90) ?? $lat;
            $this->long      = self::plainCoordinate($long, 180) ?? $long;
            $this->placename = $placename;
            $this->body      = \Idno\Core\Idno::site()->template()->sanitize_html((string) $body);
            $this->address   = $user_address;
            $this->setAccessFromRequest($access);
            $this->tags = $tags;
            $this->anonymity = ($anonymity == 'Yes' ? 'Yes' : false);

            // A check-in has a position or a place, or both. A position that is not one (text, one of the two, out of range) is never stored: the form is drawn
            // again with what was typed
            $hasPosition = $lat !== '' || $long !== '';
            if ($hasPosition && !self::isPosition($lat, $long)) {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('The position needs a latitude between -90 and 90 and a longitude between -180 and 180, as decimal numbers. You can also leave both empty and give the place.'));
            } elseif ($hasPosition || trim((string) $placename) !== '' || trim((string) $user_address) !== '') {
                // The stored title is what search looks in, so it names the place only when
                // a visitor may be told the place
                $this->title     = $this->getPublicTitle();

                $publish_status = \Idno\Core\Idno::site()->currentPage()->getTextInput('publish_status', 'published');

                if ($publish_status === 'draft') {
                    if ($this->saveAsDraft()) {
                        return true;
                    }
                } else {
                    $this->setPublishStatus('published');
                    if ($this->publish($new)) {
                        if ($new && $access == 'PUBLIC') {
                            \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getPublicTitle() . ' ' . $this->getDescription()));
                        }

                        return true;
                    }
                }
            } else {
                \Idno\Core\Idno::site()->session()->addErrorMessage(\Idno\Core\Idno::site()->language()->_('Choose a location before saving your check-in.'));
            }

            return false;

        }

        /**
         * Tells the sites this check-in mentioned that it is gone, when it announced mentions.
         */
        function deleteData()
        {
            if ($this->announcesMentions()) {
                \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getPublicTitle() . ' ' . $this->getDescription()));
            }
        }

        /**
         * The check-in as a schema.org `CheckInAction` with a `Place` (name, address and coordinates the viewer may see).
         *
         * @param  array $params Options the caller passes along; not used
         * @return array The JSON-LD description of the check-in
         */
        public function jsonLDSerialise(array $params = array())
        {

            $location = $this->location();
            $place    = ['@type' => 'Place'];
            if ($location['address'] !== '') {
                $place['address'] = $location['address'];
            }
            if ($location['placename'] !== '') {
                $place['name'] = $location['placename'];
            }
            if ($location['latitude'] !== null && $location['longitude'] !== null) {
                $place['geo'] = [
                    "@type"     => "GeoCoordinates",
                    "latitude"  => $location['latitude'],
                    "longitude" => $location['longitude']
                ];
            }

            $json = [
                "@context" => "http://schema.org",
                "@type" => "CheckInAction",
                'agent' => [
                    "@type" => "Person",
                    "name" => $this->getOwner()->getName()
                ],
                'location' => $place,
            ];

            return $json;
        }

    }

}
