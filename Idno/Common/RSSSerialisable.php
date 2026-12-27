<?php

/**
 * Something that can write itself as an item in an RSS feed.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Common {

    /**
     * The contract for an object that can write itself as an item in an RSS feed.
     */
    interface RSSSerialisable
    {

        /**
         * Writes the item as an RSS-compatible DOM element, ready to be added to a feed.
         *
         * @param  array $params Options the caller wants to pass along; what they mean is up to the implementation
         */
        public function rssSerialise(array $params = []);

    }

}
