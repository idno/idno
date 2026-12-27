<?php

declare(strict_types=1);

namespace Idno\Queue;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener;

/**
 * Tells the queue workers that are running to stop after their current event, so that their supervisor starts them again with the site as it is
 * now. A worker is a long-running process: it has the plugins that were on when it started, and an event queued for a plugin switched on since
 * would find no listener in it. This is the signal `messenger:stop-workers` gives (the framework's own listener reads it between events), sent
 * when a change is saved that a worker cannot see.
 */
final class WorkerRestart
{
    /**
     * Takes the cache pool the running workers read the restart signal from.
     */
    public function __construct(private readonly CacheItemPoolInterface $restartSignal)
    {
    }

    /**
     * Records the time of this request, which makes every worker started before it stop after its current event.
     */
    public function request(): void
    {
        $item = $this->restartSignal->getItem(StopWorkerOnRestartSignalListener::RESTART_REQUESTED_TIMESTAMP_KEY);
        $item->set(microtime(true));
        $this->restartSignal->save($item);
    }
}
