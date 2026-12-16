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

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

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
}
