<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin whose code does not load or whose services cannot be wired is left out, with every plugin that needs it, and named in the
 * container parameter `idno.broken_plugins`: the site keeps serving when its container is rebuilt.
 */
final class BrokenPluginTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    protected function setUp(): void
    {
        parent::setUp();
        // A site with no member answers with its setup page: the home page is served once it has one.
        $this->addUser('owner', admin: true);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /**
     * A listener whose constructor asks for a class no service provides, and a controller that uses it: neither can be wired.
     *
     * @return array<string, string>
     */
    private static function unwirableFiles(string $plugin): array
    {
        return [
            'Service/Thing.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\\{$plugin}\\Service;

                final class Thing
                {
                    public function __construct(private readonly \\IdnoPlugins\\{$plugin}\\Missing\\Client \$client)
                    {
                    }

                    #[\\Symfony\\Component\\EventDispatcher\\Attribute\\AsEventListener(event: 'saved')]
                    public function onSaved(object \$event): void
                    {
                    }
                }
                PHP,
            'Http/ThingController.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\\{$plugin}\\Http;

                use IdnoPlugins\\{$plugin}\\Service\\Thing;
                use Symfony\\Component\\HttpFoundation\\Response;
                use Symfony\\Component\\Routing\\Attribute\\Route;

                final class ThingController
                {
                    public function __construct(private readonly Thing \$thing)
                    {
                    }

                    #[Route('/fixture-thing/', name: 'thing')]
                    public function show(Thing \$thing): Response
                    {
                        return new Response('thing');
                    }
                }
                PHP,
        ];
    }

    /** Catches: one plugin's syntax error turning every page of the site into a 500 when the container is rebuilt. */
    public function testAPluginWithAParseErrorLeavesTheSiteServing(): void
    {
        $this->writePlugin('FixtureParseError', ['Service/Broken.php' => "<?php\nnamespace IdnoPlugins\\FixtureParseError\\Service;\nfinal class Broken { public function x( }\n"]);

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertArrayHasKey('FixtureParseError', $this->siteParameter('idno.broken_plugins'));
    }

    /** Catches: a plugin written for another version, whose listener or controller asks for a service the site has not got, failing the build. */
    public function testAPluginWhoseListenerCannotBeAutowiredLeavesTheSiteServing(): void
    {
        $this->writePlugin('FixtureUnwirable', self::unwirableFiles('FixtureUnwirable'));

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertSame(['FixtureUnwirable'], array_keys($this->siteParameter('idno.broken_plugins')));
    }

    /** Catches: a healthy plugin whose service asks for a broken plugin's service failing the build instead of being left out with it. */
    public function testAPluginThatNeedsABrokenPluginIsLeftOutToo(): void
    {
        $this->writePlugin('FixtureNeeded', self::unwirableFiles('FixtureNeeded'));
        $this->writePlugin('FixtureNeedsIt', ['Service/User.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNeedsIt\Service;

            use IdnoPlugins\FixtureNeeded\Service\Thing;

            #[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
            final class User
            {
                public function __construct(private readonly Thing $thing)
                {
                }
            }
            PHP]);

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertSame(['FixtureNeeded', 'FixtureNeedsIt'], array_keys($this->siteParameter('idno.broken_plugins')));
    }
}
