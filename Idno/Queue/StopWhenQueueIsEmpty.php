<?php

declare(strict_types=1);

namespace Idno\Queue;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Stops a worker (`service-event-queue --once`) when the queue is genuinely empty. A worker that read
 * nothing is idle, but ResilientTransport also returns nothing when the database was busy or the
 * connection lost: that is not "nothing waiting", so the worker goes on reading (the command makes it
 * sleep a moment between reads). If every read for $giveUpAfterSeconds in a row was interrupted, it
 * stops and gaveUp() says so: messages may be waiting.
 *
 * Not a container service (it is built by the command, with the transport the worker reads).
 */
final class StopWhenQueueIsEmpty implements EventSubscriberInterface
{
    private ?float $interruptedSince = null;

    private bool $gaveUp = false;

    private readonly \Closure $clock;

    /**
     * Takes the transport the worker reads, how long a run of interrupted reads lasts before the worker gives up, and a clock (the current time in seconds).
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly float $giveUpAfterSeconds = 30.0,
        ?\Closure $clock = null,
    )
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** Listens to the worker's running event, which comes after each message and whenever the worker is idle. */
    public static function getSubscribedEvents(): array
    {
        return [WorkerRunningEvent::class => 'onWorkerRunning'];
    }

    /**
     * Stops the worker when it is idle and the last read was a real empty answer. After a message it only resets the
     * clock of interrupted reads.
     */
    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if (!$event->isWorkerIdle()) {
            $this->interruptedSince = null;

            return;
        }
        if (!($this->transport instanceof ResilientTransport && $this->transport->lastGetWasInterrupted())) {
            $event->getWorker()->stop();

            return;
        }
        $now = ($this->clock)();
        $this->interruptedSince ??= $now;
        if ($now - $this->interruptedSince >= $this->giveUpAfterSeconds) {
            $this->gaveUp = true;
            $event->getWorker()->stop();
        }
    }

    /** True when the worker stopped because the database stayed busy, not because the queue was empty. */
    public function gaveUp(): bool
    {
        return $this->gaveUp;
    }
}
