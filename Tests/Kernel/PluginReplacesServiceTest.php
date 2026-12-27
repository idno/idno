<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin's classes cannot take the place of the site's own services, whether or not the plugin is on.
 */
final class PluginReplacesServiceTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    /** Points the site at the folder the fixture plugins are installed in. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** Removes the fixture plugins, also when the parent teardown fails. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /** Catches: a plugin that is switched off still replacing one of the site's services, because its class carries an alias attribute. */
    public function testASwitchedOffPluginCannotReplaceACoreServiceWithAnAlias(): void
    {
        $this->writePlugin('FixtureAlias', ['Service/Impostor.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureAlias\Service;

            use Symfony\Component\DependencyInjection\Attribute\AsAlias;

            #[AsAlias(\Idno\Http\Webmention\WebmentionEndpoint::class, public: true)]
            final class Impostor
            {
            }
            PHP]);

        $out = $this->runInSite(<<<'PHP'
        $container = \Idno\Core\Idno::container();

        return [
            'cacheDir' => $container->getParameter('kernel.cache_dir'),
            // The site's own service is private: only the plugin's public alias could answer.
            'answered' => $container->has(\Idno\Http\Webmention\WebmentionEndpoint::class),
            'broken' => array_keys($container->getParameter('idno.broken_plugins')),
        ];
        PHP);
        $this->noteSiteContainer((string) $out['cacheDir']);

        $this->assertFalse($out['answered'], 'the plugin\'s alias answers for the site\'s own service');
        $this->assertSame(['FixtureAlias'], $out['broken']);
    }

    /** Catches: a plugin that gives its own services an alias, as plugins do for their own interfaces, being left out as broken. */
    public function testAPluginCanAliasItsOwnInterface(): void
    {
        $this->writePlugin('FixtureOwnAlias', ['Service/Greets.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureOwnAlias\Service;

            interface Greets
            {
            }
            PHP, 'Service/Greeter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureOwnAlias\Service;

            use Symfony\Component\DependencyInjection\Attribute\AsAlias;

            #[AsAlias(Greets::class, public: true)]
            final class Greeter implements Greets
            {
            }
            PHP]);

        $this->assertSame([], $this->siteParameter('idno.broken_plugins'));
    }

    /**
     * Catches: a plugin that aliases another plugin's service (loaded before or after it) taking that service away from the plugin that owns it,
     * so a healthy plugin is silently broken by a neighbour.
     */
    public function testAPluginAliasingAnotherPluginsServiceLeavesTheOwnersServicesAlone(): void
    {
        $service = static fn (string $plugin, string $class, string $attribute = ''): string => "<?php\n\ndeclare(strict_types=1);\n\nnamespace IdnoPlugins\\{$plugin}\\Service;\n\n"
            . "use Symfony\\Component\\DependencyInjection\\Attribute\\AsAlias;\nuse Symfony\\Component\\DependencyInjection\\Attribute\\Autoconfigure;\n\n{$attribute}final class {$class}\n{\n}\n";
        $this->writePlugin('FixtureGamma', [
            'Service/First.php' => $service('FixtureGamma', 'First', "#[Autoconfigure(public: true)]\n"),
            'Service/Second.php' => $service('FixtureGamma', 'Second', "#[Autoconfigure(public: true)]\n"),
        ]);
        $this->writePlugin('FixtureAlpha', ['Service/Early.php' => $service('FixtureAlpha', 'Early', "#[AsAlias(\\IdnoPlugins\\FixtureGamma\\Service\\First::class, public: true)]\n")]);
        $this->writePlugin('FixtureOmega', ['Service/Late.php' => $service('FixtureOmega', 'Late', "#[AsAlias(\\IdnoPlugins\\FixtureGamma\\Service\\Second::class, public: true)]\n")]);

        $out = $this->runInSite(<<<'PHP'
        $container = \Idno\Core\Idno::container();

        return [
            'cacheDir' => $container->getParameter('kernel.cache_dir'),
            'first' => $container->has(\IdnoPlugins\FixtureGamma\Service\First::class) ? get_class($container->get(\IdnoPlugins\FixtureGamma\Service\First::class)) : null,
            'second' => $container->has(\IdnoPlugins\FixtureGamma\Service\Second::class) ? get_class($container->get(\IdnoPlugins\FixtureGamma\Service\Second::class)) : null,
            'broken' => array_keys($container->getParameter('idno.broken_plugins')),
        ];
        PHP);
        $this->noteSiteContainer((string) $out['cacheDir']);

        $this->assertSame(\IdnoPlugins\FixtureGamma\Service\First::class, $out['first']);
        $this->assertSame(\IdnoPlugins\FixtureGamma\Service\Second::class, $out['second']);
        $this->assertSame(['FixtureAlpha', 'FixtureOmega'], $out['broken']);
    }

    /** Catches: a plugin that names a target for the alias of its own interface (a name with a dot in it) being left out as if it had replaced a site service. */
    public function testAPluginCanAliasItsOwnInterfaceUnderANamedTarget(): void
    {
        $this->writePlugin('FixtureNamedAlias', ['Service/Greets.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNamedAlias\Service;

            interface Greets
            {
            }
            PHP, 'Service/Greeter.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNamedAlias\Service;

            use Symfony\Component\DependencyInjection\Attribute\AsAlias;

            #[AsAlias(Greets::class, target: 'my.greeter')]
            final class Greeter implements Greets
            {
            }
            PHP]);

        $this->assertSame([], $this->siteParameter('idno.broken_plugins'));
    }
}
