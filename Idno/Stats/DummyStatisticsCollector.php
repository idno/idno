<?php

/**
 * A statistics collector that records nothing. The site uses it when no real collector is set up, so code can always
 * report a statistic without checking whether anything is listening. Every method does nothing and returns true.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Stats {

    /** A statistics collector that records nothing. */
    class DummyStatisticsCollector extends StatisticsCollector
    {

        /**
         * Does nothing.
         *
         * @param string $stat The metric that would be decremented; ignored
         *
         * @return bool Always true
         */
        public function decrement($stat)
        {
            return true;
        }

        /**
         * Does nothing.
         *
         * @param string $stat  The metric that would be set; ignored
         * @param float  $value The value that would be set; ignored
         *
         * @return bool Always true
         */
        public function gauge($stat, $value)
        {
            return true;
        }

        /**
         * Does nothing.
         *
         * @param string $stat The metric that would be incremented; ignored
         *
         * @return bool Always true
         */
        public function increment($stat)
        {
            return true;
        }

        /**
         * Does nothing.
         *
         * @param string $stat  The metric that would be recorded in; ignored
         * @param float  $value The value that would be counted; ignored
         *
         * @return bool Always true
         */
        public function set($stat, $value)
        {
            return true;
        }

        /**
         * Does nothing.
         *
         * @param string $stat The metric that would be recorded; ignored
         * @param float  $time The elapsed time in milliseconds; ignored
         *
         * @return bool Always true
         */
        public function timing($stat, $time)
        {
            return true;
        }

    }
}
