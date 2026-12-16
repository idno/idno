<?php

    /**
     * Time and time manipulation functions.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    class Time extends \Idno\Common\Component
    {

        /**
         * Convert an epoch timestamp into an RFC2616 (HTTP) compatible date.
         *
         * @param type $timestamp Optionally, an epoch timestamp. Defaults to the current time.
         */
        public static function timestampToRFC2616($timestamp = false)
        {
            if ($timestamp === false) {
                $timestamp = time();
            }

            return \Idno\Http\Page\HttpDate::format((int)$timestamp);
        }

        /**
         * Get the GMT offset from a timezone.
         *
         * @param  string $timezone E.g as returned by $user->getTimezone()
         * @return int Offset in seconds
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
         * Take the offset produced by timezoneToGMTOffset() and display it as a printable version.
         *
         * @param  int $offset
         * @return string
         */
        public static function printTimezoneOffset($offset)
        {
            $hours = intval($offset / 3600);
            $minutes = abs(intval($offset % 3600 / 60));

            return sprintf('%+03d:%02d', $hours, $minutes);
        }

        /**
         * Work out the difference between two timezones.
         *
         * @param  type $timezone1
         * @param  type $timezone2
         * @return type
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
         * Print the difference between two timezones in a human readable way.
         *
         * @param  type $diff
         * @return string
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

