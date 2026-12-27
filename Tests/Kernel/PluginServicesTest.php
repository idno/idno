<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin's classes under `Service/` (and `Http/`, `Console/`) are services of the site's container, autowired, wherever the plugin is installed.
 */
final class PluginServicesTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    /** Writes the fixture plugin outside the checkout (once) and names its folder, so that the site loads it. */
    protected function siteEnvironment(): array
    {
        if (!is_dir($this->externalPluginPath() . '/IdnoPlugins/FixtureService')) {
            $this->writePlugin('FixtureService', [
                'Service/Greeter.php' => <<<'PHP'
                    <?php

                    declare(strict_types=1);

                    namespace IdnoPlugins\FixtureService\Service;

                    use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

                    #[Autoconfigure(public: true)]
                    final class Greeter
                    {
                        public function __construct(private readonly \Idno\Config\BootConfig $boot)
                        {
                        }

                        public function greet(): string
                        {
                            return 'hello from ' . ($this->boot->isDefault() ? 'nowhere' : 'the site');
                        }
                    }
                    PHP,
            ]);
        }

        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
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

    /** Catches: a plugin installed outside the checkout (the usual place for a third-party plugin) unable to ship services. */
    public function testAnExternalPluginsServiceIsInTheContainer(): void
    {
        $out = $this->runInSite(<<<'PHP'
        $container = \Idno\Core\Idno::container();

        return [
            'cacheDir' => $container->getParameter('kernel.cache_dir'),
            'greeting' => $container->get(\IdnoPlugins\FixtureService\Service\Greeter::class)->greet(),
        ];
        PHP);
        $this->noteSiteContainer((string) $out['cacheDir']);

        $this->assertSame('hello from the site', $out['greeting']);
    }
}
