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

    /** Tells the test's site where to find the external fixture plugins. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /** A plugin made in the checkout (whose plugins the page lists, with their plugin.ini) for one test. */
    private const LISTED = 'FixtureBrokenRow';

    /** Removes the fixture plugins this test wrote, whether or not the parent tear-down succeeded. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
            self::removeListedPlugin();
        }
    }

    /** The directory in the checkout where the listed fixture plugin is written. */
    private static function listedPluginDirectory(): string
    {
        return dirname(__DIR__, 2) . '/IdnoPlugins/' . self::LISTED;
    }

    /** Deletes the listed fixture plugin's files and directories, if they exist. */
    private static function removeListedPlugin(): void
    {
        $directory = self::listedPluginDirectory();
        foreach (['Service/Broken.php', 'Main.php', 'plugin.ini'] as $file) {
            is_file($directory . '/' . $file) && unlink($directory . '/' . $file);
        }
        is_dir($directory . '/Service') && rmdir($directory . '/Service');
        is_dir($directory) && rmdir($directory);
    }

    /** The plugins the site stores as enabled. @return list<string> */
    private function storedPlugins(): array
    {
        return array_values((array) $this->runInSite('return \Idno\Core\Idno::site()->config()->config[\'plugins\'] ?? [];'));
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

    /** Catches: a plugin that broke while enabled (after an upgrade, say) that the administrator cannot switch off, and that comes back once repaired. */
    public function testTheAdministratorCanSwitchOffAPluginThatBroke(): void
    {
        $this->writePlugin(self::PLUGIN, ['Service/Broken.php' => "<?php\nnamespace IdnoPlugins\\" . self::PLUGIN . "\\Service;\nfinal class Broken { public function x( }\n"]);
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal(self::PLUGIN) . ');'));
        $this->addUser('admin', self::PASSWORD, admin: true);
        $cookie = $this->loginCookie('admin', self::PASSWORD);

        $page = $this->site()->request('GET', 'admin/plugins/', ['Cookie' => $cookie]);

        $this->assertSame(1, preg_match('~<form[^>]*>(?:(?!</form>).)*name="plugin" value="' . self::PLUGIN . '"(?:(?!</form>).)*value="uninstall"~s', $page->body), 'a Disable form for the plugin');
        $disabled = $this->site()->request('POST', 'admin/plugins/', ['Cookie' => $cookie], self::formToken($page->body, 'admin/plugins/') + ['plugin' => self::PLUGIN, 'plugin_action' => 'uninstall']);
        $this->assertTrue($disabled->json()['status'] ?? null);
        $this->assertNotContains(self::PLUGIN, $this->storedPlugins());
    }

    /** Catches: a broken plugin of the list shown twice, or in its row without the reason it could not be loaded, or with a button that cannot work. */
    public function testABrokenPluginOfTheListSaysWhyInItsRow(): void
    {
        $directory = self::listedPluginDirectory();
        mkdir($directory . '/Service', 0777, true);
        file_put_contents($directory . '/plugin.ini', "[Plugin description]\nname = 'Zz broken row plugin'\nversion = '1.0'\nauthor = 'Test'\ndescription = 'A plugin whose code does not load.'\n");
        file_put_contents($directory . '/Main.php', "<?php\nnamespace IdnoPlugins\\" . self::LISTED . " { class Main extends \\Idno\\Common\\Plugin {} }\n");
        file_put_contents($directory . '/Service/Broken.php', "<?php\nnamespace IdnoPlugins\\" . self::LISTED . "\\Service;\nfinal class Broken { public function x( \"<b>\" }\n");
        $this->addUser('admin', self::PASSWORD, admin: true);
        $cookie = $this->loginCookie('admin', self::PASSWORD);
        $reason = $this->siteParameter('idno.broken_plugins')[self::LISTED] ?? null;
        $this->assertIsString($reason);

        $page = $this->site()->request('GET', 'admin/plugins/', ['Cookie' => $cookie]);

        $this->assertSame(1, substr_count($page->body, htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE)), 'the reason, once');
        $this->assertSame(1, preg_match('~id="plugin-' . strtolower(self::LISTED) . '".*Zz broken row plugin.*' . preg_quote(htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE), '~') . '~s', $page->body), 'in the plugin\'s row');
        $this->assertStringNotContainsString('value="' . self::LISTED . '"', $page->body, 'no form names the plugin');
    }
}
