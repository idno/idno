<?php

namespace Idno\Exceptions {

    /**
     * Exception whose message is written for the person looking at the page, and may be shown
     * to any visitor.
     *
     * Throw it when you want a visitor to read the reason, for example `throw new FriendlyException('That handle is taken.')`.
     * The message should be translated before it is thrown.
     */
    class FriendlyException extends \RuntimeException implements Friendly
    {
    }
}
