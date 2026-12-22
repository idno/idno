<?php

namespace Idno\Exceptions {

    /**
     * Thrown when a request or an operation is refused for a security reason (a check that must not be skipped has
     * failed). Its message is taken to be fit for any visitor to read, so keep it free of internals.
     */
    class SecurityException extends \RuntimeException
    {
    }
}
