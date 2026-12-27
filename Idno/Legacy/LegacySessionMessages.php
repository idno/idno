<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Page\SessionMessages;

/**
 * Keeps the messages a page leaves for the next page the visitor sees (a notice that something was saved, an error) in the legacy session, where the
 * next page draws them. The text is HTML, so the caller escapes whatever came from a person.
 */
final class LegacySessionMessages implements SessionMessages
{
    /**
     * Queues a message for the next page the visitor loads.
     *
     * @param string $html the message, as HTML (drawn as it is)
     * @param string $type added to the message's CSS class, such as `alert-info`
     */
    public function add(string $html, string $type = 'alert-info'): void
    {
        Idno::site()->session()->addMessage($html, $type);
    }

    /**
     * Queues an error message (type `alert-danger`) for the next page the visitor loads.
     *
     * @param string $html the message, as HTML (drawn as it is)
     */
    public function addError(string $html): void
    {
        Idno::site()->session()->addErrorMessage($html);
    }

    /**
     * Queues a message to show before the ones already waiting.
     *
     * @param string $html the message, as HTML (drawn as it is)
     * @param string $type added to the message's CSS class, such as `alert-info`
     */
    public function addAtStart(string $html, string $type = 'alert-info'): void
    {
        Idno::site()->session()->addMessageAtStart($html, $type);
    }
}
