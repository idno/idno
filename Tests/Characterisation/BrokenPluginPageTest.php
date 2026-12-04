<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * The plugins page names a plugin that could not be loaded, with the reason, and does not let the administrator enable it.
 */
final class BrokenPluginPageTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    private const PLUGIN = 'FixtureBrokenPage';

    private const PASSWORD = 'correct-horse-battery-9';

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

    /** Catches: a broken plugin silently missing from the plugins page, or enabled there and then answering nowhere with no word why. */
    public function testTheAdministratorSeesWhyAPluginCannotBeEnabled(): void
    {
        // A file that does not parse: the reason quotes the code, so it holds characters the page must escape.
        $this->writePlugin(self::PLUGIN, ['Service/Broken.php' => "<?php\nnamespace IdnoPlugins\\" . self::PLUGIN . "\\Service;\nfinal class Broken { public function x( \"<b>\" }\n"]);
        $this->addUser('admin', self::PASSWORD, admin: true);
        $cookie = $this->loginCookie('admin', self::PASSWORD);
        $reason = $this->siteParameter('idno.broken_plugins')[self::PLUGIN] ?? null;
        $this->assertIsString($reason);

        $page = $this->site()->request('GET', 'admin/plugins/', ['Cookie' => $cookie]);

        $this->assertSame(200, $page->status);
        $this->assertStringContainsString(self::PLUGIN, $page->body);
        $this->assertStringContainsString(htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE), $page->body, 'the reason, escaped');
        $this->assertStringNotContainsString('value="' . self::PLUGIN . '"', $page->body, 'no form names the plugin');

        $enabled = $this->site()->request('POST', 'admin/plugins/', ['Cookie' => $cookie], self::formToken($page->body, 'admin/plugins/') + ['plugin' => self::PLUGIN, 'plugin_action' => 'install']);

        $this->assertSame(200, $enabled->status);
        $this->assertFalse($enabled->json()['status'] ?? null, 'enabling it is refused');
        $this->assertNotContains(self::PLUGIN, (array) $this->runInSite('return \Idno\Core\Idno::site()->config()->config[\'plugins\'] ?? [];'));
    }
}
