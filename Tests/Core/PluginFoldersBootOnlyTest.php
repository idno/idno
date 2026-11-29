<?php

namespace Tests\Core {

    use Idno\Core\Idno;

    /**
     * The folders plugins are loaded from come from the server's configuration, never from the
     * stored settings: a value in the database (a restored backup, say) must not make the site
     * run code from another directory.
     */
    class PluginFoldersBootOnlyTest extends \PHPUnit\Framework\TestCase
    {
        private $original = null;
        private $server = [];
        private $folder = '';
        private $bootSettings = [];

        protected function setUp(): void
        {
            $this->original = Idno::site()->db()->getAnyRecord('config');
            $this->server   = $_SERVER;
            $this->bootSettings = Idno::site()->config()->ini_config;
            $this->folder   = sys_get_temp_dir() . '/idno-extplugins-' . bin2hex(random_bytes(6));
        }

        protected function tearDown(): void
        {
            $_SERVER = $this->server;
            Idno::site()->config()->ini_config = $this->bootSettings;
            if ($this->original) {
                Idno::site()->db()->saveRecord('config', $this->original);
            }
            Idno::site()->config()->init();
            Idno::site()->config()->load();
            $this->remove($this->folder);
        }

        private function remove(string $path): void
        {
            if (is_dir($path)) {
                foreach (scandir($path) as $entry) {
                    if ($entry !== '.' && $entry !== '..') {
                        $this->remove($path . '/' . $entry);
                    }
                }
                rmdir($path);
            } elseif (file_exists($path)) {
                unlink($path);
            }
        }

        private function makePlugin(string $name): void
        {
            mkdir($this->folder . '/IdnoPlugins/' . $name, 0777, true);
            $code = "<?php\nnamespace IdnoPlugins\\{$name} { class Main extends \\Idno\\Common\\Plugin {} }\n";
            file_put_contents($this->folder . '/IdnoPlugins/' . $name . '/Main.php', $code);
        }

        private function setBootPath(): void
        {
            $_SERVER['IDNO_EXTERNAL_PLUGIN_PATH'] = $this->folder;
            Idno::site()->config()->ini_config    = [];
        }

        private function loadFromExternalPath(string $name): void
        {
            $method = new \ReflectionMethod(\Idno\Core\Plugins::class, 'loadFromExternalPath');
            $method->setAccessible(true);
            $method->invoke(Idno::site()->plugins(), $name);
        }

        /**
         * A backup restored with a stored plugin folder or external path made the site include
         * code from that folder.
         */
        public function testStoredPluginFoldersAreNotLoaded()
        {
            $record = $this->original ?: [];
            $record['external_plugin_path'] = $this->folder;
            $record['directloadplugins']    = ['StoredFolderPlugin' => $this->folder . '/IdnoPlugins/StoredFolderPlugin'];
            Idno::site()->db()->saveRecord('config', $record);

            Idno::site()->config()->init();
            Idno::site()->config()->load();

            $this->assertEmpty(Idno::site()->config()->external_plugin_path);
            $this->assertEmpty(Idno::site()->config()->directloadplugins);
        }

        /**
         * An external plugin switched on from the plugins page stopped loading after the next
         * settings save, and the path itself was written to the database.
         */
        public function testExternalPluginLoadsFromBootPathAndSurvivesSave()
        {
            $name = 'ExtBootPlugin' . bin2hex(random_bytes(3));
            $this->makePlugin($name);
            $this->setBootPath();
            Idno::site()->config()->init();
            $this->assertSame($this->folder, Idno::site()->config()->external_plugin_path);

            $this->assertTrue(Idno::site()->plugins()->enable($name));
            $stored = Idno::site()->db()->getAnyRecord('config');
            $this->assertContains($name, $stored['plugins']);
            $this->assertArrayNotHasKey('external_plugin_path', $stored);
            $this->assertArrayNotHasKey('directloadplugins', $stored);

            Idno::site()->config()->save();
            $this->assertSame($this->folder, Idno::site()->config()->external_plugin_path);
            $this->loadFromExternalPath($name);
            $this->assertTrue(class_exists("IdnoPlugins\\{$name}\\Main", false));
        }

        /**
         * A plugin name from the stored list that is not plain letters and digits is never used
         * to build a path.
         */
        public function testOddPluginNameLoadsNothing()
        {
            $this->setBootPath();
            Idno::site()->config()->init();
            mkdir($this->folder . '/IdnoPlugins/a', 0777, true);
            file_put_contents($this->folder . '/IdnoPlugins/a/Main.php', "<?php\nnamespace { define('IDNO_ODD_PLUGIN_LOADED', true); }\n");
            $this->loadFromExternalPath('../IdnoPlugins/a');
            $this->assertFalse(defined('IDNO_ODD_PLUGIN_LOADED'));
        }
    }
}
