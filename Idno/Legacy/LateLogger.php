<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * A logger that fetches the logger it writes through when the first line is written: the legacy
 * services that are built before the site's logger exists (the queue) log through it.
 */
final class LateLogger extends AbstractLogger
{
    private ?LoggerInterface $logger = null;

    /**
     * @param \Closure(): LoggerInterface $factory Builds the logger to write through; called once, when the first line is written
     */
    public function __construct(private readonly \Closure $factory)
    {
    }

    /**
     * Writes the line through the real logger, fetching it first if this is the first line.
     *
     * @param mixed                $level   The PSR-3 level of the line (`error`, `warning`, ...)
     * @param string|\Stringable   $message The line to write
     * @param array<string, mixed> $context Values for the message's placeholders
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        ($this->logger ??= ($this->factory)())->log($level, $message, $context);
    }
}
