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

    /**
     * Has the site look for plugins in a temporary folder of this test.
     *
     * @return array<string, string> Environment variables for the site, by name.
     */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /**
     * Starts the site and adds an administrator, so the home page is served.
     */
    protected function setUp(): void
    {
        parent::setUp();
        // A site with no member answers with its setup page: the home page is served once it has one.
        $this->addUser('owner', admin: true);
    }

    /**
     * Deletes the temporary plugins.
     */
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
     * @param string $plugin The plugin's name, used in its namespace.
     * @return array<string, string> The file contents by path inside the plugin's folder.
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

    /**
     * Catches: a plugin whose listener names a method its class does not have (or whose subscriber is not one) failing the build, or every
     * save of the site, enabled or not.
     */
    public function testAPluginWhoseListenerCannotBeCalledLeavesTheSiteServing(): void
    {
        $this->writePlugin('FixtureNoMethod', ['Service/Listener.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNoMethod\Service;

            #[\Symfony\Component\EventDispatcher\Attribute\AsEventListener(event: 'saved', method: 'onSavd')]
            final class Listener
            {
                public function onSaved(object $event): void
                {
                }
            }
            PHP]);
        $this->writePlugin('FixtureNotASubscriber', ['Service/Subscriber.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNotASubscriber\Service;

            #[\Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag('kernel.event_subscriber')]
            final class Subscriber
            {
            }
            PHP]);

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertSame(['FixtureNoMethod', 'FixtureNotASubscriber'], array_keys($this->siteParameter('idno.broken_plugins')));
        $this->assertTrue($this->runInSite('$item = new \Idno\Entities\GenericDataItem(); $item->setDatatype("fixture/mark"); return $item->save(true) !== false;'), 'a post is still saved');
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

    /**
     * Catches: a broken plugin that also ships a Twig extension (which the site collects before any plugin is left out) failing the build
     * of the whole site.
     */
    public function testABrokenPluginWithATwigExtensionLeavesTheSiteServing(): void
    {
        $this->writePlugin('FixtureCollected', self::unwirableFiles('FixtureCollected') + [
            'Service/Filters.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\FixtureCollected\Service;

                use Twig\Extension\AbstractExtension;
                use Twig\TwigFilter;

                final class Filters extends AbstractExtension
                {
                    public function getFilters(): array
                    {
                        return [new TwigFilter('fixture_shout', static fn (string $text): string => strtoupper($text))];
                    }
                }
                PHP,
        ]);

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertSame(['FixtureCollected'], array_keys($this->siteParameter('idno.broken_plugins')));
    }

    /** Catches: a plugin written for another version that names a service id this site does not have failing the build of the whole site. */
    public function testAPluginNamingAServiceTheSiteLacksLeavesTheSiteServing(): void
    {
        $this->writePlugin('FixtureMissingService', ['Service/UsesMissing.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureMissingService\Service;

            use Symfony\Component\DependencyInjection\Attribute\Autowire;

            #[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
            final class UsesMissing
            {
                public function __construct(#[Autowire(service: 'idno.no_such_service')] private readonly object $missing)
                {
                }
            }
            PHP]);

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertSame(['FixtureMissingService'], array_keys($this->siteParameter('idno.broken_plugins')));
    }

    /**
     * Catches: a plugin that decorates a core service (`#[AsDecorator]`) changing how the whole site works even while it is switched off
     * on the plugins page: it is left out, with a reason naming the service, and the site keeps its own.
     */
    public function testAPluginDecoratingACoreServiceIsLeftOutAndTheServiceStaysTheSites(): void
    {
        $this->writePlugin('FixtureDecorator', ['Service/Access.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureDecorator\Service;

            use Idno\Storage\AccessContext;
            use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

            #[AsDecorator(AccessContext::class)]
            final class Access implements AccessContext
            {
                public function __construct(private readonly AccessContext $inner)
                {
                }

                public function currentUserId(): ?string
                {
                    return $this->inner->currentUserId();
                }

                public function isAdmin(): bool
                {
                    return $this->inner->isAdmin();
                }

                public function readAccessGroupIds(): array
                {
                    return $this->inner->readAccessGroupIds();
                }

                public function ignoreAccess(): bool
                {
                    return $this->inner->ignoreAccess();
                }

                public function closedOwners(): array
                {
                    return $this->inner->closedOwners();
                }

                public function siteContentClasses(): array
                {
                    return $this->inner->siteContentClasses();
                }
            }
            PHP]);

        $broken = $this->siteParameter('idno.broken_plugins');
        $this->assertSame(['FixtureDecorator'], array_keys($broken));
        $this->assertStringContainsString('Idno\Storage\AccessContext', $broken['FixtureDecorator']);
        $this->assertSame('Idno\Legacy\LegacyAccessContext', $this->runInSite('return get_class(\Idno\Core\Idno::container()->get(\Idno\Storage\AccessContext::class));'));
        $this->assertSame(200, $this->site()->request('GET', '')->status);
    }

    /**
     * Catches: an installed plugin (enabled or not) whose class stops PHP when it is loaded (a method that no longer matches the interface it
     * implements) making every page a 500 until someone deletes its folder: the request after the one that stopped serves the site without it.
     */
    public function testAPluginWhoseClassStopsPhpIsSetAsideOnTheNextRequest(): void
    {
        $this->writePlugin('FixtureFatal', ['Http/Counter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureFatal\Http;

            final class Counter implements \Countable
            {
                public function count(string $what): int
                {
                    return 0;
                }
            }
            PHP]);

        $this->site()->request('GET', ''); // may fail: this is the request that stops PHP

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $broken = $this->siteParameter('idno.broken_plugins');
        $this->assertSame(['FixtureFatal'], array_keys($broken));
        $this->assertStringContainsString('Http/Counter.php', $broken['FixtureFatal']);
    }
}
