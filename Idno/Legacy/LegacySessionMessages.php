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
    public function add(string $html, string $type = 'alert-info'): void
    {
        Idno::site()->session()->addMessage($html, $type);
    }

    public function addError(string $html): void
    {
        Idno::site()->session()->addErrorMessage($html);
    }

    public function addAtStart(string $html, string $type = 'alert-info'): void
    {
        Idno::site()->session()->addMessageAtStart($html, $type);
    }
}
