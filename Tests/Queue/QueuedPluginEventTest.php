<?php

declare(strict_types=1);

namespace Tests\Queue;

use Tests\Kernel\PluginListenerGateTest;
use Tests\Support\ExternalPlugins;

/**
 * An event that waited in the queue is replayed by the worker under its name to every listener of it: the container's listeners of an
 * enabled plugin too, not only those the legacy application added.
 */
final class QueuedPluginEventTest extends AsyncSiteTestCase
{
    use ExternalPlugins;

    /** The async site's environment plus the path where the test writes its plugin. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** Removes the plugin files the test wrote, even when the parent's tear down fails. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /** Catches: a queued event replayed by name reaching only legacy listeners, so a plugin's container listener misses everything queued. */
    public function testAQueuedEventReplayedByTheWorkerReachesAContainerListener(): void
    {
        $this->addUser('owner', admin: true);
        $this->writePlugin(PluginListenerGateTest::PLUGIN, PluginListenerGateTest::markerFiles());
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(PluginListenerGateTest::PLUGIN) . ');'));
        $marks = $this->externalPluginPath() . '/IdnoPlugins/' . PluginListenerGateTest::PLUGIN . '/marks';

        $this->runInSite(
            '$user = \Idno\Entities\User::getByHandle("owner");' . "\n"
            . 'return \Idno\Core\Idno::site()->queue()->enqueue("default", "saved", ["object" => $user], $user->getID());'
        );
        $this->assertSame(['saved'], array_column($this->queuedEvents(), 'event'), 'the event waits in the queue');
        $this->assertFileDoesNotExist($marks, 'and nothing has heard it yet');

        $worker = $this->runWorkerOnce();

        $this->assertSame(0, $worker['exit'], $worker['output']);
        $this->assertFileExists($marks, 'the worker\'s replay reached the plugin\'s listener' . $worker['output']);
        $this->assertSame("saved cli\n", (string) file_get_contents($marks), 'once');
        $this->assertSame([], $this->failedEvents());
    }
}
