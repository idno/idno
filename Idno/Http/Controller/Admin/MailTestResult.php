<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * What came of the test mail. Not sent: `explanation` says why, in plain words for an administrator (one fixed sentence for the kind of failure and the mail
 * server's own reply, never a user name, a password or an exception's text). When `threw` is true the mail could not even be put together and
 * `explanation` is what a visitor may be told of the exception (a technical message is replaced by a plain one outside debug mode); it is text, not markup.
 */
final class MailTestResult
{
    public function __construct(
        public readonly bool $sent,
        public readonly string $explanation,
        public readonly bool $threw = false,
    )
    {
    }
}
