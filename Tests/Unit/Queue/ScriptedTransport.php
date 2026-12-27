<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * A transport whose reads are scripted: each get() takes the next step, a Throwable to throw or the
 * envelopes to return; past the end it is empty.
 */
final class ScriptedTransport implements TransportInterface
{
    /**
     * Takes the script to play back.
     *
     * @param list<\Throwable|list<Envelope>> $script One step for each get(), in order: a Throwable to throw, or the envelopes to return.
     */
    public function __construct(private array $script)
    {
    }

    /** Takes the next scripted step: throws it if it is a Throwable, otherwise returns its envelopes (none once the script is spent). */
    public function get(): iterable
    {
        $step = array_shift($this->script) ?? [];
        if ($step instanceof \Throwable) {
            throw $step;
        }

        return $step;
    }

    /** Does nothing: acknowledging an envelope is not recorded. */
    public function ack(Envelope $envelope): void
    {
    }

    /** Does nothing: rejecting an envelope is not recorded. */
    public function reject(Envelope $envelope): void
    {
    }

    /** Returns the envelope as given, sending nothing. */
    public function send(Envelope $envelope): Envelope
    {
        return $envelope;
    }
}
