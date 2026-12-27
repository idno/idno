<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Controller\Portability\JobQueue;

/**
 * What the export pages ask of the site's queue of events, over the legacy application's queue (`Idno::site()->queue()`).
 */
final class LegacyJobQueue implements JobQueue
{
    /** Whether the site's queue hands events to a worker, rather than running them after the response. */
    public function isAsynchronous(): bool
    {
        return Idno::site()->queue()->isAsynchronous();
    }

    /**
     * Queues the event on the default queue to run as the given member. False when the queue refuses it.
     */
    public function enqueue(string $event, array $data, string $runAs): bool
    {
        return Idno::site()->queue()->enqueue('default', $event, $data, $runAs) !== false;
    }
}
