<?php

    /**
     * A lazy version of `array_map()`: wraps any iterator and hands out each of its values after passing it through a
     * function, one at a time, as the loop asks for it. Nothing is computed for values the loop never reaches.
     *
     * Example: `foreach (new MappingIterator($entities, fn ($e) => $e->getTitle()) as $title) { ... }`
     */

namespace Idno\Common {

    class MappingIterator extends \IteratorIterator
    {

        private $func;

        /**
         * @param \Traversable $iterator The values to map
         * @param callable     $func     Called with each value; what it returns is what the loop sees
         */
        function __construct($iterator, $func)
        {
            parent::__construct($iterator);
            $this->func = $func;
        }

        /**
         * The current value of the wrapped iterator, passed through the function.
         *
         * @return mixed
         */
        function current()
        {
            return call_user_func($this->func, parent::current());
        }

    }
}
