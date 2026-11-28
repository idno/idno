<?php

declare(strict_types=1);

namespace Idno\Http\Page;

/**
 * The messages a page leaves for the next page the browser loads, shown once. `Idno\Legacy\LegacySessionMessages` keeps them in the session. The text is
 * markup, so a caller escapes whatever a person supplied.
 */
interface SessionMessages
{
    public function add(string $html, string $type = 'alert-info'): void;

    public function addError(string $html): void;

    /**
     * Put before the messages already waiting.
     */
    public function addAtStart(string $html, string $type = 'alert-info'): void;
}
