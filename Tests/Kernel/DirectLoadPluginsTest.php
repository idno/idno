<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * Plugin code is loaded only from the checkout, from the directory the server's configuration names as `external_plugin_path`, and from the folders
 * the server's own configuration lists as `directloadplugins`: a value in the settings the database holds names no folder to load code from.
 */
final class DirectLoadPluginsTest extends PrivateSiteTestCase
{
    /** @var list<string> */
    private array $directories = [];

    private string $bootDirectory = '';

    /** Points the site at a plugin directory with one plugin (BootLoaded), made once for the test. */
    protected function siteEnvironment(): array
    {
        if ($this->bootDirectory === '') {
            $this->bootDirectory = $this->makePluginDirectory('BootLoaded');
        }

        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->bootDirectory];
    }

    /** Removes the plugin directories the test made, after the site is stopped. */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach ($this->directories as $directory) {
                foreach (glob($directory . '/IdnoPlugins/*') ?: [] as $plugin) {
                    @unlink($plugin . '/Main.php');
                    @rmdir($plugin);
                }
                @rmdir($directory . '/IdnoPlugins');
                @rmdir($directory);
            }
        }
    }

    /** Makes a directory in the temporary directory holding a plugin of this name that has an empty Main class, and returns its path. */
    private function makePluginDirectory(string $plugin): string
    {
        $directory = sys_get_temp_dir() . '/idno-direct-' . bin2hex(random_bytes(6));
        mkdir($directory . '/IdnoPlugins/' . $plugin, 0777, true);
        file_put_contents(
            $directory . '/IdnoPlugins/' . $plugin . '/Main.php',
            "<?php\nnamespace IdnoPlugins\\{$plugin} { class Main extends \\Idno\\Common\\Plugin {} }\n"
        );
        $this->directories[] = $directory;

        return $directory;
    }

    /**
     * Catches: a `directloadplugins` entry written to the database (a restored backup, an import, a compromised administrator account) making the site
     * include `Main.php` from any folder it names on the next request.
     */
    public function testAFolderNamedInTheStoredSettingsIsNeverLoaded(): void
    {
        $stored = $this->makePluginDirectory('StoredLoaded');
        $this->runInSite('$folder = ' . $this->literal($stored . '/IdnoPlugins/StoredLoaded') . ';' . <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $document = $store->findLatest('config') ?: [];
        $document['directloadplugins'] = ['StoredLoaded' => $folder];
        $store->save('config', $document);

        return true;
        PHP);

        $out = $this->runInSite(<<<'PHP'
        return [
            'loaded' => class_exists('IdnoPlugins\StoredLoaded\Main', false),
            'configured' => \Idno\Core\Idno::site()->config()->directloadplugins,
        ];
        PHP);

        $this->assertFalse($out['loaded']);
        $this->assertEmpty($out['configured']);
    }

    /**
     * Catches: an external plugin enabled from the plugins page vanishing on the next request now that no folder is stored for it: it is found again from
     * the stored plugin list and the server's `external_plugin_path`.
     */
    public function testAnExternalPluginOnTheStoredPluginListStillLoadsOnTheNextRequest(): void
    {
        $this->runInSite(<<<'PHP'
        return \Idno\Core\Idno::site()->plugins()->enable('BootLoaded');
        PHP);

        $out = $this->runInSite(<<<'PHP'
        return [
            'loaded' => class_exists('IdnoPlugins\BootLoaded\Main', false),
            'instantiated' => isset(\Idno\Core\Idno::site()->plugins()->plugins['BootLoaded']),
        ];
        PHP);

        $this->assertTrue($out['loaded']);
        $this->assertTrue($out['instantiated']);
    }

    /**
     * Catches: the server's own `directloadplugins` setting (config.ini) no longer working.
     */
    public function testAFolderTheServersConfigurationNamesIsStillLoaded(): void
    {
        $boot = $this->makePluginDirectory('ServerLoaded');
        $out = $this->runInSite('$folder = ' . $this->literal($boot . '/IdnoPlugins/ServerLoaded') . ';' . <<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $config->config['directloadplugins'] = ['ServerLoaded' => $folder];
        \Idno\Core\Idno::site()->plugins()->init();

        return class_exists('IdnoPlugins\ServerLoaded\Main', false);
        PHP);

        $this->assertTrue($out);
    }

    /**
     * Catches: a server's direct-load folder silently replacing a plugin Idno ships, which the container (built from the shipped plugin) would
     * not agree with: the checkout's plugin wins, as it does over `external_plugin_path`.
     */
    public function testADirectLoadFolderDoesNotReplaceABundledPlugin(): void
    {
        // A bundled plugin the test site does not enable, so that nothing has loaded its class before the loader runs.
        $copy = $this->makePluginDirectory('Atmosphere');
        $out = $this->runInSite('$folder = ' . $this->literal($copy . '/IdnoPlugins/Atmosphere') . ';' . <<<'PHP'
        $loadedBefore = class_exists('IdnoPlugins\Atmosphere\Main', false);
        $config = \Idno\Core\Idno::site()->config();
        $config->config['directloadplugins'] = ['Atmosphere' => $folder];
        \Idno\Core\Idno::site()->plugins()->init();

        return [
            'loadedBefore' => $loadedBefore,
            'file' => (new \ReflectionClass('IdnoPlugins\Atmosphere\Main'))->getFileName(),
        ];
        PHP);

        $this->assertFalse($out['loadedBefore']);
        $this->assertSame(realpath(dirname(__DIR__, 2) . '/IdnoPlugins/Atmosphere/Main.php'), $out['file']);
    }

    /**
     * Catches: a site whose stored plugin list names a plugin that is no longer shipped (an upgrader's site after a bundled plugin was removed) failing
     * to boot, or dropping the plugins that are still there: the entry is skipped, stays in the stored list, and every other plugin loads.
     */
    public function testAStoredPluginWhoseFolderIsGoneIsSkippedAtBoot(): void
    {
        $this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $config->config['plugins'][] = 'GoneFromDisk';
        $config->save();

        return true;
        PHP);

        $out = $this->runInSite(<<<'PHP'
        $plugins = \Idno\Core\Idno::site()->plugins();

        return [
            'gone' => isset($plugins->getLoaded()['GoneFromDisk']),
            'others' => count($plugins->getLoaded()),
            'stored' => in_array('GoneFromDisk', \Idno\Core\Idno::site()->config()->plugins, true),
        ];
        PHP);

        $this->assertFalse($out['gone']);
        $this->assertGreaterThan(0, $out['others']);
        $this->assertTrue($out['stored'], 'nothing rewrites the stored list');
    }
}
