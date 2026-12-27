<?php

    /**
     * Static helpers for HTTP dates and time zone offsets: used for headers, and for showing a post's
     * time zone next to the viewer's own.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /** Static helpers that format HTTP dates and work with time zone offsets. */
    class Time extends \Idno\Common\Component
    {

        /**
         * Converts a Unix timestamp into an HTTP date, such as `Fri, 18 Dec 2026 09:30:00 GMT`.
         *
         * @param  int|false $timestamp Seconds since the epoch. Defaults to now.
         * @return string The HTTP date
         */
        public static function timestampToRFC2616($timestamp = false)
        {
            if ($timestamp === false) {
                $timestamp = time();
            }

            return \Idno\Http\Page\HttpDate::format((int)$timestamp);
        }

        /**
         * The current offset from UTC of a time zone, daylight saving included.
         *
         * @param  string $timezone A zone name such as `America/Los_Angeles`, as `$user->getTimezone()` returns.
         * @return int Offset in seconds. A value that is not a time zone counts as UTC (0).
         */
        public static function timezoneToGMTOffset($timezone)
        {

            $now = new \DateTime('now', new \DateTimeZone('UTC'));
            try {
                $now->setTimezone(new \DateTimeZone((string) $timezone));
            } catch (\Exception $e) {
                // A value that is no time zone (stored by an older version, or sent by hand) is read as UTC rather than stopping the page
                return 0;
            }

            return $now->getOffset();

        }

        /**
         * Formats an offset from timezoneToGMTOffset() as `+05:30` or `-08:00`.
         *
         * @param  int $offset Seconds.
         * @return string The offset as a signed hours-and-minutes string
         */
        public static function printTimezoneOffset($offset)
        {
            $hours = intval($offset / 3600);
            $minutes = abs(intval($offset % 3600 / 60));

            return sprintf('%+03d:%02d', $hours, $minutes);
        }

        /**
         * The difference between two time zones, as the first one's offset minus the second's.
         *
         * @param  string $timezone1 A zone name.
         * @param  string $timezone2 A zone name.
         * @return int|false Seconds, or false when either is empty or not a time zone.
         */
        public static function timezoneDiff($timezone1, $timezone2)
        {

            if (empty($timezone1)) {
                return false;
            }
            if (empty($timezone2)) {
                return false;
            }

            foreach (array($timezone1, $timezone2) as $zone) {
                try {
                    new \DateTimeZone((string) $zone);
                } catch (\Exception $e) {
                    return false;
                }
            }

            $offset1 = self::timezoneToGMTOffset($timezone1);
            $offset2 = self::timezoneToGMTOffset($timezone2);

            return $offset1-$offset2;
        }

        /**
         * Describes a difference from timezoneDiff() in words, such as "5 hours 30 minutes ahead"
         * or "2 hours behind", in the site's language.
         *
         * @param  int $diff Seconds.
         * @return string Empty when the difference is zero.
         */
        public static function printTimezoneDiff($diff)
        {
            if ($diff == 0) {
                return '';
            }

            $language = \Idno\Core\Idno::site()->language();
            $hours = abs(intval($diff / 3600));
            $minutes = abs(intval($diff % 3600 / 60));

            $hoursText = $hours != 0 ? $language->plural('%d hour', '%d hours', $hours) : '';
            $minutesText = $minutes != 0 ? $language->plural('%d minute', '%d minutes', $minutes) : '';
            // translators: the hours and the minutes of a time zone's difference, such as "5 hours 30 minutes": a language may order or punctuate them
            $time = ($hoursText !== '' && $minutesText !== '') ? $language->_('%1$s %2$s', [$hoursText, $minutesText]) : $hoursText . $minutesText;

            if ($diff > 0) {
                // translators: how far a time zone is ahead of the time zone of the person looking at the page, not UTC; %s is a length of time such as "5 hours 30 minutes"
                return $language->_('%s ahead', [$time]);
            }

            // translators: how far a time zone is behind the time zone of the person looking at the page, not UTC; %s is a length of time such as "5 hours 30 minutes"
            return $language->_('%s behind', [$time]);
        }

    }

}

