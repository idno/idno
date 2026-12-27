<?php

declare(strict_types=1);

namespace Tests\Queue;

/**
 * What the `event_queue` setting means to the code that asks the site's queue: the queue says it is
 * asynchronous exactly when the setting chose the asynchronous one, and the ActivityPub admin page is
 * served either way (the site federates with or without it; without, each delivery is made inside the
 * request). A site with `event_queue = 'AsynchronousQueue'` here; see QueueSettingSynchronousSiteTest
 * for one without.
 */
class QueueSettingSiteTest extends AsyncSiteTestCase
{
    /** Whether the site's queue is expected to be the asynchronous one; a subclass that tests the other setting says false. */
    protected function expectsAsynchronousQueue(): bool
    {
        return true;
    }

    // Catches the admin page failing, or the queue misreporting its kind, under either setting.
    public function testTheQueueReportsItsKindAndTheActivityPubPageIsServed(): void
    {
        $cookie = $this->registerUser('alice');
        $page = $this->site()->request('GET', 'admin/activitypub', ['Cookie' => $cookie]);

        $this->assertSame(200, $page->status, substr($page->body, 0, 500) . $this->serverLog());
        $this->assertSame($this->expectsAsynchronousQueue(), $this->runInSite('return \\Idno\\Core\\Idno::site()->queue()->isAsynchronous();'));
    }
}
