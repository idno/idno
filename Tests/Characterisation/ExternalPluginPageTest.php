<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin installed in `external_plugin_path`, as the plugin guide tells third-party authors to install one, is listed on the plugins page and
 * can be switched on there.
 */
final class ExternalPluginPageTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    private const PLUGIN = 'FixtureExternalRow';

    private const PASSWORD = 'correct-horse-battery-9';

    /** Points the site at the folder the fixture plugin is installed in. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** Removes the fixture plugin's folder, also when the parent teardown fails. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /** Catches: a plugin installed outside the checkout that has no row on the plugins page, so the administrator cannot switch it on. */
    public function testAnExternalPluginIsListedAndCanBeEnabledFromThePluginsPage(): void
    {
        $this->writePlugin(self::PLUGIN, [
            'plugin.ini' => "[Plugin description]\nname = 'Zz external plugin'\nversion = '1.0'\nauthor = 'Test'\ndescription = 'A plugin outside the checkout.'\n",
            'Http/HelloController.php' => <<<'PHP'
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\FixtureExternalRow\Http;

                use Symfony\Component\HttpFoundation\Response;
                use Symfony\Component\Routing\Attribute\Route;

                final class HelloController
                {
                    #[Route('/fixture-external-row/', name: 'hello', methods: ['GET'])]
                    public function hello(): Response
                    {
                        return new Response('hello from outside the checkout');
                    }
                }
                PHP,
        ]);
        $this->addUser('admin', self::PASSWORD, admin: true);
        $cookie = $this->loginCookie('admin', self::PASSWORD);
        $this->siteParameter('idno.broken_plugins'); // notes the site's container for removal
        $this->assertSame(404, $this->site()->request('GET', 'fixture-external-row/')->status, 'off until enabled');

        $page = $this->site()->request('GET', 'admin/plugins/', ['Cookie' => $cookie]);

        $this->assertSame(1, preg_match('~id="plugin-' . strtolower(self::PLUGIN) . '".*Zz external plugin~s', $page->body), 'a row for the plugin');
        $this->assertStringContainsString('value="' . self::PLUGIN . '"', $page->body, 'a form that enables it');

        $enabled = $this->site()->request('POST', 'admin/plugins/', ['Cookie' => $cookie], self::formToken($page->body, 'admin/plugins/') + ['plugin' => self::PLUGIN, 'plugin_action' => 'install']);

        $this->assertTrue($enabled->json()['status'] ?? null);
        $served = $this->site()->request('GET', 'fixture-external-row/');
        $this->assertSame(200, $served->status);
        $this->assertSame('hello from outside the checkout', $served->body);
    }
}
