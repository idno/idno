<?php

/**
 * A timer that adds up. Start it with Timer::start(), stop it with stop() each time round a loop, and read the total
 * of all the stops with value(): useful for finding how much of a loop's time one section takes.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Stats {

    class TotalTimer extends Timer
    {

        /** @var array<string, float> the seconds added up so far for each timer */
        private static $timerTotals = [];

        /**
         * Adds the time since the timer was started to its running total.
         *
         * The timer keeps running from its original start, so call Timer::start() again before the next round, or
         * the second stop will count the first round again.
         *
         * @param  string $timer
         * @return float The total so far, in seconds
         * @throws \Idno\Exceptions\TechnicalException When the timer was never started
         */
        public static function stop($timer)
        {

            $value = parent::value($timer);

            if (!isset(static::$timerTotals[$timer])) {
                static::$timerTotals[$timer] = $value;
            } else {
                static::$timerTotals[$timer] += $value;
            }

            return static::$timerTotals[$timer];
        }

        /**
         * Reads the total of all stops of a timer. Unlike Timer::value(), this does not read the clock: it only
         * returns what stop() has added up.
         *
         * @param  string $timer
         * @return float The total in seconds
         * @throws \Idno\Exceptions\TechnicalException When stop() was never called for the timer
         */
        public static function value($timer)
        {

            if (isset(static::$timerTotals[$timer])) {
                return static::$timerTotals[$timer];
            }

            throw new \Idno\Exceptions\TechnicalException(\Idno\Core\Idno::site()->language()->_("Timer %s has not been started.", [$timer]));
        }

    }

}
