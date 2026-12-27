<?php

/**
 * What a statistics collector offers: a way to report timings, gauges, counts and sets to a metrics service
 * (StatsD, for example). A plugin provides one by extending this class.
 * DummyStatisticsCollector is the one used when none is set up.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Stats {

    /**
     * The base class of a collector that reports timings, gauges, counts and sets to a metrics service.
     */
    abstract class StatisticsCollector extends \Idno\Common\Component
    {

        /**
         * Records how long something took.
         *
         * @param string $stat The metric to record
         * @param float  $time The elapsed time in milliseconds
         * */
        abstract public function timing($stat, $time);

        /**
         * Sets a gauge, a value that goes up and down (the size of a queue, say), to a value.
         *
         * @param string $stat  The metric to set
         * @param float  $value The new value
         * */
        abstract public function gauge($stat, $value);

        /**
         * Records a value in a set, which counts the unique values it has been given (distinct visitors, say).
         *
         * @param string $stat  The metric to record in
         * @param float  $value The value to count once
         * */
        abstract public function set($stat, $value);

        /**
         * Adds one to a counter metric.
         *
         * @param  string $stat The metric to increment
         * @return boolean True when the collector took the value
         * */
        abstract public function increment($stat);

        /**
         * Takes one off a counter metric.
         *
         * @param  string $stat The metric to decrement
         * @return boolean True when the collector took the value
         * */
        abstract public function decrement($stat);
    }

}
