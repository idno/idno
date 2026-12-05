<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Characterisation\SiteResponse;
use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin's controllers answer only while the plugin is enabled: a plugin that is switched off, broken, or not yet runnable because the
 * site's database needs upgrading answers at its addresses exactly as an address nobody registered does.
 */
final class PluginGateTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    private const PLUGIN = 'FixtureRoutes';

    private const PATH = '/fixture-routes/hello/';

    /** An address no page and no plugin has, of the same shape. */
    private const UNKNOWN = '/fixture-routes/nowhere/';

    private const BODY = 'hello from a plugin controller';

    /** @var string a script PHP runs before every request of the site, that bars ActivityPub (the rig keeps it on in `alwaysplugins`, which an environment variable cannot list) */
    private string $barring = '';

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    protected function siteIni(): array
    {
        if (!str_contains($this->getName(false), 'ActivityPubIsOff')) {
            return [];
        }
        $this->barring = (string) tempnam(sys_get_temp_dir(), 'idno-bar-');
        file_put_contents($this->barring, "<?php\n\$_SERVER['IDNO_ANTIPLUGINS'] = ['ActivityPub'];\n");

        return ['auto_prepend_file' => $this->barring];
    }

    protected function setUp(): void
    {
        parent::setUp();
        // A site with no member answers with its setup page.
        $this->addUser('owner', admin: true);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
            if ($this->barring !== '') {
                @unlink($this->barring);
            }
        }
    }

    /**
     * The plugin's files: a controller of one site page, and more.
     *
     * @param array<string, string> $more
     */
    private function writeRoutesPlugin(array $more = []): void
    {
        $this->writePlugin(self::PLUGIN, [
            'Http/HelloController.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\FixtureRoutes\Http;

                use Idno\Http\Page\PageContext;
                use Idno\Http\Page\SitePage;
                use Symfony\Component\HttpFoundation\Response;
                use Symfony\Component\Routing\Attribute\Route;

                final class HelloController
                {
                    #[Route('/{lead}fixture-routes/hello{slash}', name: 'hello', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
                    #[SitePage(name: 'IdnoPlugins\FixtureRoutes\Pages\Hello')]
                    public function hello(PageContext $page): Response
                    {
                        return new Response('hello from a plugin controller');
                    }
                }
                PHP,
            'Service/HelloMentions.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\FixtureRoutes\Service;

                use Idno\Http\Webmention\ReceivedWebmention;
                use Idno\Http\Webmention\ReceivesWebmentions;
                use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

                #[AsTaggedItem(index: 'IdnoPlugins\FixtureRoutes\Pages\Hello')]
                final class HelloMentions implements ReceivesWebmentions
                {
                    public function receivesFor(string $route): bool
                    {
                        return true;
                    }

                    public function accepts(string $route, array $arguments): bool
                    {
                        return true;
                    }

                    public function receiveWebmention(string $route, array $arguments, ReceivedWebmention $mention): bool
                    {
                        return true;
                    }
                }
                PHP,
        ] + $more);
    }

    private function enable(): void
    {
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(self::PLUGIN) . ');'));
    }

    /**
     * Asserts that the answer at the plugin's address is the answer at an address nobody registered: the same status, type and page (the
     * address itself, and the form tokens that change with every page, aside).
     */
    private function assertAnsweredAsUnknown(SiteResponse $answer, string $what): void
    {
        $unknown = $this->site()->request('GET', self::UNKNOWN);
        $this->assertNotSame(200, $answer->status, $what);
        $this->assertSame($unknown->status, $answer->status, $what);
        $this->assertSame(self::headers($unknown, self::UNKNOWN), self::headers($answer, self::PATH), $what);
        $this->assertSame(self::page($unknown->body, self::UNKNOWN), self::page($answer->body, self::PATH), $what);
    }

    /**
     * The header lines as sent, name in lower case => values, with what changes with every request or with the address taken out: the date,
     * the length (the address is in the page), a cookie's value and expiry time, a nonce, and the address itself.
     *
     * @return array<string, list<string>>
     */
    private static function headers(SiteResponse $answer, string $path): array
    {
        $headers = [];
        foreach ($answer->lines as $line) {
            [$name, $value] = array_map('trim', explode(':', $line, 2) + [1 => '']);
            $name = strtolower($name);
            if ($name === 'date' || $name === 'content-length') {
                continue;
            }
            $value = str_replace([$path, rtrim($path, '/')], '{path}', $value);
            $value = (string) preg_replace("/nonce-[^']+/", 'nonce-{value}', $value);
            if ($name === 'set-cookie') {
                $value = (string) preg_replace(['/^([^=;]+)=[^;]*/', '/expires=[^;]*/i'], ['$1={value}', 'expires={time}'], $value);
            }
            $headers[$name][] = $value;
        }
        ksort($headers);

        return $headers;
    }

    /** The page with its address (in it, and in the body's classes) and the values that change with every page (form tokens and their times) taken out. */
    private static function page(string $body, string $path): string
    {
        $body = str_replace([$path, rtrim($path, '/'), 'page-' . str_replace('/', '-', trim($path, '/'))], '{path}', $body);

        return (string) preg_replace(['/(name="__bT[a-zA-Z]+"\s+value=")[^"]*"/', '/("__bT[a-zA-Z]+"\s*:\s*")[^"]*"/', '/(data-[a-z-]*token[a-z-]*=")[^"]*"/i'], '$1"', $body);
    }

    /** Catches: a plugin the administrator switched off still serving its pages (and its 404 telling a visitor the plugin is installed). */
    public function testADisabledPluginsAddressIsTheNotFoundPage(): void
    {
        $this->writeRoutesPlugin();

        $this->assertAnsweredAsUnknown($this->site()->request('GET', self::PATH), 'the address of a plugin that is not enabled');
    }

    /** Catches: an enabled plugin's controller unreachable (its routes not loaded, or the gate shutting an enabled plugin out). */
    public function testAnEnabledPluginsAddressIsServed(): void
    {
        $this->writeRoutesPlugin();
        $this->enable();

        $answer = $this->site()->request('GET', self::PATH);

        $this->assertSame(200, $answer->status, $answer->body);
        $this->assertSame(self::BODY, $answer->body);
    }

    /** Catches: a plugin the administrator switched off still taking webmentions at its pages (and the endpoint fetching their sources). */
    public function testADisabledPluginsPageTakesNoWebmention(): void
    {
        $this->writeRoutesPlugin();
        $target = '$target = \\Idno\\Core\\Idno::container()->get(\\Idno\\Http\\Webmention\\WebmentionTargets::class)'
            . '->resolve(\\Idno\\Core\\Idno::site()->config()->getURL() . ' . $this->literal(ltrim(self::PATH, '/')) . '); return $target?->page;';

        $this->assertNull($this->runInSite($target), 'no target while the plugin is not enabled');
        $this->enable();
        $this->assertSame('IdnoPlugins\\FixtureRoutes\\Pages\\Hello', $this->runInSite($target), 'the plugin\'s page once it is enabled');
    }

    /** Catches: an enabled plugin whose services could not be wired still answering at its addresses (with a server error, or half-working). */
    public function testABrokenPluginsAddressIsTheNotFoundPage(): void
    {
        $this->writeRoutesPlugin(['Service/Needy.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureRoutes\Service;

            #[\Symfony\Component\DependencyInjection\Attribute\Autoconfigure(public: true)]
            final class Needy
            {
                public function __construct(private readonly \IdnoPlugins\FixtureRoutes\Missing\Client $client)
                {
                }
            }
            PHP]);
        $this->enable();

        $this->assertArrayHasKey(self::PLUGIN, $this->siteParameter('idno.broken_plugins'));
        $this->assertAnsweredAsUnknown($this->site()->request('GET', self::PATH), 'the address of an enabled plugin that could not be loaded');
    }

    /**
     * Catches: one installed plugin with a mistake in a route's address or requirements (which Symfony finds only when it compiles every route
     * together) answering every page of the site with a server error, even while the plugin is not enabled.
     *
     * @dataProvider malformedRoutes
     */
    public function testAMalformedPluginRouteLeavesTheSiteServing(string $route): void
    {
        $this->writeRoutesPlugin(['Http/BadController.php' => <<<PHP
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\\FixtureRoutes\\Http;

            use Symfony\\Component\\HttpFoundation\\Response;
            use Symfony\\Component\\Routing\\Attribute\\Route;

            final class BadController
            {
                {$route}
                public function bad(): Response
                {
                    return new Response('bad');
                }
            }
            PHP]);

        $home = $this->site()->request('GET', '/');
        $this->assertSame(200, $home->status, 'the home page');
        $this->assertArrayHasKey(self::PLUGIN, $this->siteParameter('idno.broken_plugins'), 'named, with why, on the plugins page');
        $this->assertAnsweredAsUnknown($this->site()->request('GET', self::PATH), 'the address of the plugin\'s good route');
    }

    /** @return array<string, array{string}> */
    public static function malformedRoutes(): array
    {
        return [
            'a placeholder used twice' => ["#[Route('/fixture-routes/bad/{a}/{a}', name: 'bad')]"],
            'a placeholder that starts with a digit' => ["#[Route('/fixture-routes/bad/{1abc}', name: 'bad')]"],
            'a requirement that is no pattern' => ["#[Route('/fixture-routes/bad/{a}', name: 'bad', requirements: ['a' => '('])]"],
            // (the address would name the plugin the gate asks about: a disabled plugin's page served at /fixture-routes/bad/Status)
            'a placeholder named for the plugin mark' => ["#[Route('/fixture-routes/bad/{_idno_plugin}', name: 'bad')]"],
        ];
    }

    /**
     * Catches: an enabled plugin left out because its code did not load still reserving a core address for its controller (which is not
     * served), so that core's page there (here a member's profile) answers "not found".
     */
    public function testABrokenPluginLeavesTheAddressesItReservesToCore(): void
    {
        $this->writeRoutesPlugin([
            'Main.php' => <<<'PHP'
                <?php
                namespace IdnoPlugins\FixtureRoutes {
                    class Main extends \Idno\Common\Plugin
                    {
                        function registerPages()
                        {
                            \Idno\Core\Idno::site()->routes()->reserveForController('/profile/([^\/]+)/?');
                        }
                    }
                }
                PHP,
            'Service/Broken.php' => "<?php\nnamespace IdnoPlugins\\FixtureRoutes\\Service;\nfinal class Broken { public function x( }\n",
        ]);
        $this->enable();
        $this->assertArrayHasKey(self::PLUGIN, $this->siteParameter('idno.broken_plugins'));

        $profile = $this->site()->request('GET', '/profile/owner/');

        $this->assertSame(200, $profile->status, 'core\'s profile page');
        $this->assertStringContainsString('h-card', $profile->body);
    }

    /**
     * Catches: a site that switched federation off (ActivityPub is not enabled) still serving actor documents at a member's address, or losing the
     * member's profile page there.
     */
    public function testWhileActivityPubIsOffTheActorAddressIsTheProfile(): void
    {
        $this->addUser('bob');

        $answer = $this->site()->request('GET', '/actor/bob/', ['Accept' => 'application/activity+json']);
        $this->assertSame(200, $answer->status, $answer->body);
        $this->assertStringNotContainsString('activity+json', implode("\n", $answer->lines), 'no actor document');
        $this->assertStringContainsString('h-card', $answer->body, 'the profile page');
        $this->assertSame(404, $this->site()->request('GET', '/actor/bob/outbox/', ['Accept' => 'application/activity+json'])->status, 'no outbox either');
    }

    /** Catches: a plugin's code running before the site's database is upgraded (the legacy application, which the plugin needs, is not there). */
    public function testDuringTheSchemaGateNoPluginAddressIsServed(): void
    {
        $this->writeRoutesPlugin();
        $this->enable();
        $this->assertSame(200, $this->site()->request('GET', self::PATH)->status, 'served while the schema is current');

        // A migration that is pending again closes the gate.
        $this->siteConnection()->executeStatement("delete from idno_migrations where version like '%Version20261121000000'");

        $this->assertAnsweredAsUnknown($this->site()->request('GET', self::PATH), 'the address of an enabled plugin while the database needs upgrading');
    }
}
