<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Translation\Message;

/**
 * One thing the installer checked about the server: what it is, whether it is fine, and, when it is
 * not, what that means and how to fix it, in words for someone who is not a system administrator. The
 * words are `Message`s: the page shows them in the reader's language, the command line in English. The
 * command is a shell command and is never translated.
 */
final class CheckResult
{
    public const OK = 'ok';
    public const FAIL = 'fail';
    public const WARN = 'warn';

    public function __construct(
        public readonly string $id,
        public readonly string $state,
        public readonly Message $title,
        public readonly ?Message $meaning = null,
        public readonly ?Message $fix = null,
        public readonly string $command = '',
    )
    {
    }
}
