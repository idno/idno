<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Config\BootConfig;
use Idno\Http\PluginRouteLoader;
use Idno\Kernel\BrokenPlugins;
use Idno\Kernel\InstalledPlugins;
use Idno\Kernel\PluginAutoloader;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Routing\AttributeRouteControllerLoader;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBag;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes of a plugin's controllers, as config/routes.php adds them after core's: named and marked as the plugin's, never ahead of a core
 * route, and without a settings or account page that forgot the flag keeping it closed. One plugin installed outside the checkout, loaded once
 * (its classes stay declared for the rest of the process).
 */
final class PluginRoutesTest extends TestCase
{
    private static string $directory = '';

    /** Write the plugin that sits outside the checkout, with its controllers, in a directory of its own. */
    public static function setUpBeforeClass(): void
    {
        self::$directory = sys_get_temp_dir() . '/idno-plugin-routes-' . bin2hex(random_bytes(6));
        $plugin = self::$directory . '/external/IdnoPlugins/FixtureNames';
        mkdir($plugin . '/Http', 0777, true);
        mkdir(self::$directory . '/project', 0777, true);
        file_put_contents($plugin . '/Main.php', "<?php\nnamespace IdnoPlugins\\FixtureNames { class Main extends \\Idno\\Common\\Plugin {} }\n");
        file_put_contents($plugin . '/Http/NamesController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNames\Http;

            use Idno\Http\Page\PageContext;
            use Idno\Http\Page\SitePage;
            use Symfony\Component\HttpFoundation\Response;
            use Symfony\Component\Routing\Attribute\Route;

            final class NamesController
            {
                #[Route('/fixture-names/plugins/', name: 'idno_admin_plugins')]
                public function samename(): Response
                {
                    return new Response('');
                }

                #[Route('/session/login', name: 'login', priority: 100)]
                public function login(): Response
                {
                    return new Response('');
                }

                #[Route('/account/fixture-names/forgot/', name: 'forgot')]
                #[SitePage(name: 'IdnoPlugins\FixtureNames\Pages\Forgot')]
                public function forgot(PageContext $page): Response
                {
                    return new Response('');
                }

                #[Route('/account/fixture-names/key/', name: 'key')]
                public function key(): Response
                {
                    return new Response('');
                }

                #[Route('/admin/fixture-names/export/', name: 'export')]
                public function export(): Response
                {
                    return new Response('');
                }

                #[Route('/account/fixture-names/flagged/', name: 'flagged')]
                #[SitePage(name: 'IdnoPlugins\FixtureNames\Pages\Flagged', accountPage: true)]
                public function flagged(PageContext $page): Response
                {
                    return new Response('');
                }
            }
            PHP);
        $clash = self::$directory . '/external/IdnoPlugins/FixtureClash';
        mkdir($clash . '/Http', 0777, true);
        file_put_contents($clash . '/Main.php', "<?php\nnamespace IdnoPlugins\\FixtureClash { class Main extends \\Idno\\Common\\Plugin {} }\n");
        file_put_contents($clash . '/Http/ClashController.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureClash\Http;

            use Symfony\Component\HttpFoundation\Response;
            use Symfony\Component\Routing\Attribute\Route;

            #[Route('/fixture-clash/{item}')]
            final class ClashController
            {
                #[Route('/{item}', name: 'twice')]
                public function twice(): Response
                {
                    return new Response('');
                }

                #[Route('/', name: 'fine')]
                public function fine(): Response
                {
                    return new Response('');
                }
            }
            PHP);
    }

    /** Delete the directory the plugin was written in. */
    public static function tearDownAfterClass(): void
    {
        if (self::$directory !== '' && is_dir(self::$directory)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::$directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir(self::$directory);
        }
    }

    /** The plugin's routes, loaded as config/routes.php loads them. */
    private static function pluginRoutes(): RouteCollection
    {
        $boot = new BootConfig(['external_plugin_path' => self::$directory . '/external'], false);
        PluginAutoloader::register(InstalledPlugins::discover(self::$directory . '/project', $boot));
        $broken = new BrokenPlugins(new ContainerBag(new Container(new ParameterBag(['idno.broken_plugins' => []]))));
        $loader = new PluginRouteLoader(self::$directory . '/project', $boot, $broken, static fn (): LoggerInterface => new NullLogger());
        $loader->setResolver(new LoaderResolver([new AttributeDirectoryLoader(new FileLocator(), new AttributeRouteControllerLoader()), $loader]));

        return $loader->load('plugins', PluginRouteLoader::TYPE);
    }

    /** Core's routes and then the plugin's, in one collection, as the router has them. */
    private static function siteRoutes(): RouteCollection
    {
        $site = new RouteCollection();
        $site->add('idno_admin_plugins', new Route('/admin/plugins/', ['_controller' => 'Core::plugins']));
        $site->add('idno_session_login', new Route('/session/login', ['_controller' => 'Core::login']));
        $site->addCollection(self::pluginRoutes());

        return $site;
    }

    /** Catches: a plugin route named like a core route replacing it (the core page vanishing when the plugin is installed). */
    public function testPluginRouteNamesCarryThePluginPrefix(): void
    {
        $routes = self::siteRoutes();

        $this->assertSame('Core::plugins', $routes->get('idno_admin_plugins')?->getDefault('_controller'), 'core\'s route is still core\'s');
        $plugin = $routes->get('plugin_fixturenames_idno_admin_plugins');
        $this->assertNotNull($plugin);
        $this->assertSame('/fixture-names/plugins/', $plugin->getPath());
        $this->assertSame('FixtureNames', $plugin->getDefault('_idno_plugin'), 'marked as the plugin\'s, for the gate');
    }

    /** Catches: a plugin taking over a core page (the sign-in page) with a route at a higher priority than core's. */
    public function testAPluginRouteIsNeverMatchedBeforeACoreRoute(): void
    {
        $matched = (new UrlMatcher(self::siteRoutes(), new RequestContext()))->match('/session/login');

        $this->assertSame('idno_session_login', $matched['_route']);
    }

    /**
     * Catches: a plugin route that only its class's prefix makes impossible to compile (a placeholder used twice) failing the compilation of
     * every route of the site, so that every page answers with a server error; that plugin has no routes, the others keep theirs.
     */
    public function testAPluginWithARouteThatCannotBeCompiledHasNoRoutes(): void
    {
        $routes = self::siteRoutes();

        $this->assertNull($routes->get('plugin_fixtureclash_fine'), 'none of the plugin\'s routes');
        $this->assertNotNull($routes->get('plugin_fixturenames_flagged'), 'another plugin\'s routes');
        (new \Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper($routes))->dump();
    }

    /** Catches: a plugin's page under /account that forgot `accountPage` served open to signed API requests. */
    public function testAPluginAccountPageThatForgetsItsFlagIsNotServed(): void
    {
        $routes = self::pluginRoutes();

        $this->assertNull($routes->get('plugin_fixturenames_forgot'));
        $this->assertNotNull($routes->get('plugin_fixturenames_flagged'));
    }

    /**
     * Catches: a plugin's plain controller (a JSON endpoint, no `#[SitePage]`) under /account or /admin served, where a request signed with a
     * leaked API key reaches it: the account-page refusal of signed requests is the site page lifecycle's.
     */
    public function testAPluginControllerUnderAccountOrAdminThatIsNoSitePageIsNotServed(): void
    {
        $routes = self::pluginRoutes();

        $this->assertNull($routes->get('plugin_fixturenames_key'));
        $this->assertNull($routes->get('plugin_fixturenames_export'));
        $this->assertNotNull($routes->get('plugin_fixturenames_idno_admin_plugins'), 'a plain controller elsewhere is served');
    }
}
