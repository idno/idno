<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Exceptions\ConfigurationException;
use Idno\Translation\Message;

/**
 * Something wrong with what a person asked the installer to do, said so that anyone may read it: the exception's message is the English
 * sentence (for the command line and the logs), and `message()` is the same sentence as a `Message`, which a page shows in the reader's
 * language. It is a `ConfigurationException`, so what catches that still catches it.
 */
final class InstallProblem extends ConfigurationException
{
    /**
     * Makes the exception from the problem; its message is the problem's English text.
     *
     * @param Message $problem what went wrong, in words anyone may read
     */
    public function __construct(private readonly Message $problem, int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($problem->english(), $code, $previous);
    }

    /**
     * The problem as a `Message`, to show in the reader's language.
     */
    public function message(): Message
    {
        return $this->problem;
    }

    /**
     * What a page shows for a failure: the sentence of an `InstallProblem`, else the exception's own words as they are.
     */
    public static function of(\Throwable $failure): Message
    {
        return $failure instanceof self ? $failure->problem : Message::verbatim($failure->getMessage());
    }
}
