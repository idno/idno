<?php

    /**
     * A stand-in for something that lives on another site, kept so the site can refer to it. It is never written
     * back to the other site, and save() does nothing.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    /**
     * A stand-in for an object on another site, kept so the site can refer to it; it is never saved.
     */
    #[\Idno\Storage\Attribute\AsEntity('remote_object')]
    class RemoteObject extends \Idno\Entities\BaseObject implements \JsonSerializable
    {

        /**
         * Does nothing. A remote object is owned by the other site, so there is nothing to store here.
         *
         * @param  bool   $add_to_feed Ignored
         * @param  string $feed_verb   Ignored
         * @return bool Always false
         */
        public function save($add_to_feed = false, $feed_verb = 'post')
        {
            // TODO: use a remote API to save to external sources if we have permission to
            return false;
        }

    }

}

