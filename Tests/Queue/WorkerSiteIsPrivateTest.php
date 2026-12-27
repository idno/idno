<?php

declare(strict_types=1);

namespace Tests\Queue;

use Tests\Kernel\PluginListenerGateTest;
use Tests\Support\ExternalPlugins;

/**
 * A worker that booted while the site was public must not keep acting as if it still were once an administrator has made the site private: the job
 * that starts afterwards announces nothing to other servers.
 */
final class WorkerSiteIsPrivateTest extends AsyncSiteTestCase
{
    use ExternalPlugins;

    private const LISTENERS = <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace IdnoPlugins\FixtureListener\Service;

        use Idno\Core\Event;
        use Idno\Core\Idno;
        use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

        final class PrivacyProbe
        {
            /** Stands for an administrator saving the site's settings in another process while this worker runs: the stored setting changes, this process's copy does not. */
            #[AsEventListener(event: 'fixture/make-private')]
            public function makePrivate(Event $event): void
            {
                $stored = Idno::site()->db()->getAnyRecord('config');
                $stored['walled_garden'] = true;
                Idno::site()->db()->saveRecord('config', $stored);
            }

            #[AsEventListener(event: 'fixture/probe')]
            public function probe(Event $event): void
            {
                file_put_contents(dirname(__DIR__) . '/marks', (Idno::site()->config()->isPublicSite() ? 'public' : 'private') . "\n", FILE_APPEND | LOCK_EX);
            }
        }
        PHP;

    /** Points the site at the folder that holds the external fixture plugin. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** Removes the external plugin folder after the site is stopped. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    // Catches: a long-running worker announcing posts of a site that was made private after the worker started.
    public function testAJobThatStartsAfterTheSiteWentPrivateSeesASitePrivate(): void
    {
        $this->addUser('owner', admin: true);
        $this->writePlugin(PluginListenerGateTest::PLUGIN, ['Service/PrivacyProbe.php' => self::LISTENERS]);
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(PluginListenerGateTest::PLUGIN) . ');'));
        $marks = $this->externalPluginPath() . '/IdnoPlugins/' . PluginListenerGateTest::PLUGIN . '/marks';

        foreach (['fixture/probe', 'fixture/make-private', 'fixture/probe'] as $event) {
            $this->runInSite('return \Idno\Core\Idno::site()->queue()->enqueue("default", ' . $this->literal($event) . ', [], false);');
        }

        $worker = $this->runWorkerOnce();

        $this->assertSame(0, $worker['exit'], $worker['output']);
        $this->assertSame("public\nprivate\n", (string) file_get_contents($marks), 'the first job ran on a public site, the one after the change on a private one');
    }
}
