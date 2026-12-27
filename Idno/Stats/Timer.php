<?php

/**
 * Named stopwatches kept in memory for the length of one request.
 *
 * Start one with `Timer::start('render')`, read it later with `Timer::value('render')` (seconds since the start,
 * with fractions), or write the reading to the debug log with `Timer::logTimer('render')`.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Stats {

    /**
     * Named stopwatches kept in memory for the length of one request.
     */
    class Timer
    {

        /** @var array<string, float> when each timer was started, from microtime(true) */
        private static $timers = [];

        /**
         * Starts a timer. Starting a name that is already running restarts it from now.
         *
         * @param string $timer the name of the timer
         */
        public static function start($timer)
        {
            self::$timers[$timer] = microtime(true);
        }

        /**
         * Reads a timer without stopping it.
         *
         * @param  string $timer the name of the timer
         * @return float The seconds, with fractions, since the timer was started
         * @throws \Idno\Exceptions\TechnicalException When no timer of that name was started
         */
        public static function value($timer)
        {

            $now = microtime(true);

            if (isset(self::$timers[$timer])) {
                return $now - self::$timers[$timer];
            }

            throw new \Idno\Exceptions\TechnicalException(\Idno\Core\Idno::site()->language()->_("Timer %s has not been started.", [$timer]));
        }

        /**
         * Writes how long a timer has been running to the debug log. A timer that was never started is logged as
         * an error message instead of throwing.
         *
         * @param string $timer the name of the timer
         */
        public static function logTimer($timer)
        {
            try {
                \Idno\Core\Idno::site()->logging()->debug(get_called_class() . " $timer has been running for " . static::value($timer) . ' seconds.');
            } catch (\Exception $e) {
                \Idno\Core\Idno::site()->logging()->debug($e->getMessage());
            }
        }

    }
}
