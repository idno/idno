<?php

/**
 * Something that can store the session of a visitor.
 */

namespace Idno\Common {

    /**
     * Implemented by a session store that wants to take over how the visitor's session is saved (a database
     * instead of files, say).
     */
    interface SessionStorageInterface
    {

        /**
         * Offers the store the current session. The implementation installs its handler and says whether it did.
         *
         * @return bool True if the store took the session, false to leave it to the next one
         */
        public function handleSession();
    }

}
