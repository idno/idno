<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Page;

use Idno\Http\Page\SessionMessages;

/**
 * The messages a page left for the next one, kept in order for a test to read.
 */
final class RecordingMessages implements SessionMessages
{
    /** @var list<array{string, string}> */
    public array $messages = [];

    /** Keeps the message with its type. */
    public function add(string $html, string $type = 'alert-info'): void
    {
        $this->messages[] = [$html, $type];
    }

    /** Keeps the message as an `alert-danger` one. */
    public function addError(string $html): void
    {
        $this->add($html, 'alert-danger');
    }

    /** Keeps the message before every message kept so far. */
    public function addAtStart(string $html, string $type = 'alert-info'): void
    {
        array_unshift($this->messages, [$html, $type]);
    }
}
