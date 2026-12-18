<?php

namespace Idno\Exceptions {

    /**
     * Exception whose message is a technical one: it is logged, and shown to visitors only
     * when the site is in debug mode. Visitors otherwise see a general message.
     *
     * Throw it for a problem only the person running the site can act on, where the message can name a file, a
     * setting or a server's answer.
     */
    class TechnicalException extends \RuntimeException implements Technical
    {
    }
}
