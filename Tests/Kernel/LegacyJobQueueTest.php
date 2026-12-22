<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Legacy\LegacyJobQueue;
use Tests\Queue\AsyncSiteTestCase;

/**
 * What the export pages ask of the site's queue (`Idno\Legacy\LegacyJobQueue`), on the rig's synchronous queue and on a site with the asynchronous one. It
 * catches: an archive started on a site that has a worker being made in the request (or never queued), because the page took the wrong queue for the site.
 */
final class LegacyJobQueueTest extends AsyncSiteTestCase
{
    public function testTheSynchronousQueueRunsTheEventAtOnceAndIsNotAsynchronous(): void
    {
        $queue = new LegacyJobQueue();

        $this->assertFalse($queue->isAsynchronous());
        $this->assertTrue($queue->enqueue('idno/test/nobody-listens', ['a' => 1], 'https://example.test/view/nobody'));
    }

    public function testTheAsynchronousQueueHoldsTheEventForTheWorker(): void
    {
        $this->addUser('ada', 'correct-horse-battery-9', 'ada@example.com', true);
        $uuid = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getUUID();');
        $before = count($this->queuedEvents());

        $answer = $this->runInSite('$queue = new \Idno\Legacy\LegacyJobQueue(); return [$queue->isAsynchronous(), $queue->enqueue("idno/test/nobody-listens", ["a" => 1], ' . $this->literal($uuid) . ')];');

        $this->assertSame([true, true], $answer);
        $queued = $this->queuedEvents();
        $this->assertCount($before + 1, $queued);
        $this->assertSame($uuid, end($queued)['runAsContext'], 'the job runs as the member who started it');
    }
}
