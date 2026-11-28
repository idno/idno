<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Page\SessionMessages;

/**
 * The messages a page leaves for the next one, in the legacy session.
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
