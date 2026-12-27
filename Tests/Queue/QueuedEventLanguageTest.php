<?php

declare(strict_types=1);

namespace Tests\Queue;

use Tests\Support\ExternalPlugins;

/**
 * What a worker does with a queued event is in the site's language, not the terminal's.
 */
final class QueuedEventLanguageTest extends AsyncSiteTestCase
{
    use ExternalPlugins;

    private const PLUGIN = 'FixtureLanguage';

    /** Names the folder outside the checkout where the site looks for the plugin this test writes. */
    protected function siteEnvironment(): array
    {
        return ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** Removes the external plugins the test wrote. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /**
     * Catches: what the worker sends to other servers (a check-in's text, a webmention's summary) being written in the language of whoever started the worker.
     */
    public function testAQueuedEventIsHandledInTheSiteLanguage(): void
    {
        $this->addUser('owner', admin: true);
        $this->writePlugin(self::PLUGIN, ['Service/Recorder.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureLanguage\Service;

            use Idno\Core\Event;
            use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

            final class Recorder
            {
                #[AsEventListener(event: 'saved')]
                public function record(Event $event): void
                {
                    file_put_contents(dirname(__DIR__) . '/language', \Idno\Core\Idno::site()->language()->getLanguage() . "\n", FILE_APPEND | LOCK_EX);
                }
            }
            PHP]);
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(self::PLUGIN) . ');'));
        $recorded = $this->externalPluginPath() . '/IdnoPlugins/' . self::PLUGIN . '/language';
        $enqueue = '$user = \Idno\Entities\User::getByHandle("owner");' . "\n"
            . 'return \Idno\Core\Idno::site()->queue()->enqueue("default", "saved", ["object" => $user], $user->getID());';

        $this->runInSite($enqueue);
        $first = $this->runWorkerOnce(['LANG' => 'de_DE.UTF-8']);
        $this->assertSame(0, $first['exit'], $first['output']);

        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->config["language"] = "fr_FR"; $config->save(); return true;');
        $this->runInSite($enqueue);
        $second = $this->runWorkerOnce(['LANG' => 'de_DE.UTF-8']);
        $this->assertSame(0, $second['exit'], $second['output']);

        $this->assertSame("en_US\nfr_FR\n", (string) file_get_contents($recorded), 'English with no site language, French with one, whatever the terminal says');
        $this->assertSame([], $this->failedEvents());
    }
}
