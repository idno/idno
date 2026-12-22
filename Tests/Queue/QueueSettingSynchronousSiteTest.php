<?php

declare(strict_types=1);

namespace Tests\Queue;

/**
 * The same checks on a site whose `event_queue` is not the asynchronous queue: the queue says it is not
 * asynchronous, and the page is still served.
 */
final class QueueSettingSynchronousSiteTest extends QueueSettingSiteTest
{
    protected function siteEnvironment(): array
    {
        return ['IDNO_EVENT_QUEUE' => 'SynchronousQueue'];
    }

    protected function expectsAsynchronousQueue(): bool
    {
        return false;
    }
}
