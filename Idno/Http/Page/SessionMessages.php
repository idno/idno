<?php

declare(strict_types=1);

namespace Idno\Http\Page;

/**
 * The messages a page leaves for the next page the browser loads, shown once. `Idno\Legacy\LegacySessionMessages` keeps them in the session. The text is
 * markup, so a caller escapes whatever a person supplied.
 */
interface SessionMessages
{
    /**
     * Leaves a message for the next page the visitor loads. `$html` is markup, so escape anything a person supplied. `$type` is the alert class, such as `alert-danger`.
     */
    public function add(string $html, string $type = 'alert-info'): void;

    /**
     * Leaves an error message for the next page the visitor loads. `$html` is markup, so escape anything a person supplied.
     */
    public function addError(string $html): void;

    /**
     * Put before the messages already waiting.
     */
    public function addAtStart(string $html, string $type = 'alert-info'): void;
}
