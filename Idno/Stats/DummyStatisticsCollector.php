<?php

/**
 * A statistics collector that records nothing. The site uses it when no real collector is set up, so code can always
 * report a statistic without checking whether anything is listening. Every method does nothing and returns true.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Stats {

    class DummyStatisticsCollector extends StatisticsCollector
    {

        /**
         * Does nothing.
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
         * @return bool Always true
         */
        public function gauge($stat, $value)
        {
            return true;
        }

        /**
         * Does nothing.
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
         * @return bool Always true
         */
        public function set($stat, $value)
        {
            return true;
        }

        /**
         * Does nothing.
         *
         * @return bool Always true
         */
        public function timing($stat, $time)
        {
            return true;
        }

    }
}
