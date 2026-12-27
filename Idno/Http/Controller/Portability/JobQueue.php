<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Portability;

/**
 * What the export pages ask of the site's queue of events: whether it is the asynchronous one (a worker makes the archive) and a way to hand it a job. The
 * legacy application implements it (`Idno\Legacy\LegacyJobQueue`), so the pages' service is built and tested without it. Facts only: when to queue, and what
 * to tell the administrator when that fails, are the service's.
 */
interface JobQueue
{
    /** Whether events are queued for a worker (`event_queue` is `AsynchronousQueue`) rather than run at once. */
    public function isAsynchronous(): bool;

    /**
     * Queues `$event` with `$data` on the `default` queue, to run as the member `$runAs`.
     *
     * @param array<string, mixed> $data The event's payload, passed to its listeners
     *
     * @return bool false when the queue could not take it
     */
    public function enqueue(string $event, array $data, string $runAs): bool;
}
