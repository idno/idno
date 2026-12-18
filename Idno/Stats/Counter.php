<?php

/**
 * Named counters kept in memory for the length of one request.
 *
 * Use them to count things while a page is built (queries run, templates drawn) and read the totals at the end.
 * The values are not stored anywhere: each request starts from zero.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Stats {

    class Counter
    {

        /**
         * The counters, by name
         *
         * @var array<string, int>
         */
        private static $counters = [];

        /**
         * Sets a counter to a value, creating it when it does not exist.
         *
         * @param string $counter
         * @param int    $value
         */
        public static function set($counter, $value)
        {

            self::$counters[$counter] = $value;

        }

        /**
         * Adds one to a counter. A counter that does not exist yet starts at 0, so the first call makes it 1.
         *
         * @param string $counter
         */
        public static function increment($counter)
        {

            $value = self::get($counter);
            $value ++;

            return self::set($counter, $value);
        }

        /**
         * Takes one off a counter. A counter that does not exist yet starts at 0, so the first call makes it -1.
         *
         * @param string $counter
         */
        public static function decrement($counter)
        {

            $value = self::get($counter);
            $value --;

            return self::set($counter, $value);
        }

        /**
         * Reads a counter.
         *
         * @param  string $counter
         * @return int The value, or 0 for a counter that was never set
         */
        public static function get($counter)
        {

            if (isset(self::$counters[$counter])) {
                return self::$counters[$counter];
            }

            return 0;
        }

        /**
         * Reads every counter, sorted by name.
         *
         * @return array<string, int>
         */
        public static function getAll()
        {

            ksort(self::$counters);

            return self::$counters;
        }
    }

}
