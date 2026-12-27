<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * `external_plugin_path`, the one directory outside the checkout that plugins are loaded from, is a setting of the server (`config.ini` or the
 * environment) and of nothing else: a value in the settings the database holds is ignored and never written back.
 */
final class ExternalPluginPathTest extends PrivateSiteTestCase
{
    private string $bootDirectory = '';

    private string $storedDirectory = '';

    private bool $configured = true;

    /**
     * Adds the external plugin directory to the site's environment, unless the test turned that off.
     */
    protected function siteEnvironment(): array
    {
        if (!$this->configured) {
            return parent::siteEnvironment();
        }
        if ($this->bootDirectory === '') {
            $this->bootDirectory = $this->makeDirectory('BootPlugin');
        }

        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->bootDirectory];
    }

    /**
     * Removes the plugin directories the test made.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach ([$this->bootDirectory, $this->storedDirectory] as $directory) {
                if ($directory !== '') {
                    foreach (glob($directory . '/IdnoPlugins/*') ?: [] as $plugin) {
                        rmdir($plugin);
                    }
                    @rmdir($directory . '/IdnoPlugins');
                    @rmdir($directory);
                }
            }
        }
    }

    /**
     * Makes a temporary directory holding an empty plugin folder with the given name, and returns its path.
     */
    private function makeDirectory(string $plugin): string
    {
        $directory = sys_get_temp_dir() . '/idno-external-' . bin2hex(random_bytes(6));
        mkdir($directory . '/IdnoPlugins/' . $plugin, 0777, true);

        return $directory;
    }

    /**
     * A directory named in the stored settings adds no place plugins are loaded from, and is not written back; the one the server's configuration names
     * still does. Catches: a setting written to the database (by a restored backup, an import, a compromised administrator account) making the site load
     * code from another directory.
     */
    public function testAStoredExternalPluginPathAddsNoPluginDirectoryAndTheBootOneStillDoes(): void
    {
        $this->storedDirectory = $this->makeDirectory('StoredPlugin');
        $out = $this->runInSite('$stored = ' . $this->literal($this->storedDirectory) . ';' . <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $document = $store->findLatest('config');
        $document['external_plugin_path'] = $stored;
        $store->save('config', $document);
        \Idno\Core\Idno::site()->config()->load();
        $site = \Idno\Core\Idno::site();
        $extensions = new \Idno\Legacy\LegacyExtensions();
        $answers = [
            'path' => $site->config()->external_plugin_path,
            'boot' => [$extensions->pluginExists('BootPlugin'), $site->plugins()->exists('BootPlugin')],
            'stored' => [$extensions->pluginExists('StoredPlugin'), $site->plugins()->exists('StoredPlugin')],
        ];
        $site->config()->save();
        $answers['written'] = array_key_exists('external_plugin_path', $store->findLatest('config'));

        return $answers;
        PHP);
        $this->assertSame($this->bootDirectory, $out['path'], 'the configuration\'s value is the one in force');
        $this->assertSame([true, true], $out['boot']);
        $this->assertSame([false, false], $out['stored']);
        $this->assertFalse($out['written'], 'the setting is never saved');
    }

    /**
     * On a site whose configuration names no such directory, a stored one is not a plugin directory at all. Catches: code loaded from a directory that only
     * the database names.
     */
    public function testAStoredExternalPluginPathIsNoPluginDirectoryOnASiteThatConfiguresNone(): void
    {
        $this->configured = false;
        $this->storedDirectory = $this->makeDirectory('StoredPlugin');
        $out = $this->runInSite('$stored = ' . $this->literal($this->storedDirectory) . ';' . <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $document = $store->findLatest('config');
        $document['external_plugin_path'] = $stored;
        $store->save('config', $document);
        $site = \Idno\Core\Idno::site();
        $site->config()->load();

        return [empty($site->config()->external_plugin_path), (new \Idno\Legacy\LegacyExtensions())->pluginExists('StoredPlugin'), $site->plugins()->exists('StoredPlugin')];
        PHP);

        $this->assertSame([true, false, false], $out);
    }
}
