<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Config\BootConfig;
use Idno\Kernel\InstalledPlugin;
use Idno\Kernel\InstalledPlugins;
use PHPUnit\Framework\TestCase;

/**
 * Which plugin code a site has: the checkout's own plugins first, then the server's `external_plugin_path`, then its `directloadplugins` folders.
 */
final class InstalledPluginsTest extends TestCase
{
    private string $root = '';

    /** Makes an empty temporary directory to hold the test's project. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/idno-installed-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    /** Removes the temporary directory and everything in it. */
    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * Makes a plugin directory holding a `Main.php`.
     *
     * @param string $directory The directory to make.
     * @return string The directory's real path.
     */
    private function plugin(string $directory): string
    {
        mkdir($directory, 0777, true);
        file_put_contents($directory . '/Main.php', "<?php\n");

        return (string) realpath($directory);
    }

    /**
     * The plugins found under the test project, with a boot configuration made of the values.
     *
     * @param array<string, mixed> $values The boot configuration's values by name (the external plugin path, the plugins loaded directly).
     *
     * @return array<string, InstalledPlugin> The plugins found, by name.
     */
    private function discover(array $values): array
    {
        $found = [];
        foreach (InstalledPlugins::discover($this->root . '/project', new BootConfig($values, false)) as $plugin) {
            $this->assertArrayNotHasKey($plugin->name, $found, 'a plugin is listed once');
            $found[$plugin->name] = $plugin;
        }

        return $found;
    }

    /** Catches: an external copy of a bundled plugin replacing the one the checkout ships. */
    public function testACheckoutPluginShadowsAnExternalOneOfTheSameName(): void
    {
        $shipped = $this->plugin($this->root . '/project/IdnoPlugins/Shared');
        $this->plugin($this->root . '/external/IdnoPlugins/Shared');
        $only = $this->plugin($this->root . '/external/IdnoPlugins/OnlyOutside');

        $found = $this->discover(['external_plugin_path' => $this->root . '/external']);

        $this->assertSame($shipped, $found['Shared']->directory);
        $this->assertSame('checkout', $found['Shared']->origin);
        $this->assertSame($only, $found['OnlyOutside']->directory);
        $this->assertSame('external', $found['OnlyOutside']->origin);
    }

    /** Catches: a server's direct-load folder replacing a plugin the checkout ships, which the legacy loader and the container would not agree on. */
    public function testACheckoutPluginShadowsADirectLoadFolderOfTheSameName(): void
    {
        $shipped = $this->plugin($this->root . '/project/IdnoPlugins/Shared');
        $this->plugin($this->root . '/direct/Shared');
        $only = $this->plugin($this->root . '/direct/Elsewhere');

        $found = $this->discover(['directloadplugins' => [
            'Shared' => $this->root . '/direct/Shared',
            'Elsewhere' => $this->root . '/direct/Elsewhere',
        ]]);

        $this->assertSame($shipped, $found['Shared']->directory);
        $this->assertSame('checkout', $found['Shared']->origin);
        $this->assertSame($only, $found['Elsewhere']->directory);
        $this->assertSame('direct', $found['Elsewhere']->origin);
    }

    /** Catches: a folder named `a.b` or `3D` (or a direct-load name with a slash) becoming part of a class namespace. */
    public function testANameThatIsNotAlphanumericIsSkipped(): void
    {
        $this->plugin($this->root . '/project/IdnoPlugins/a.b');
        $this->plugin($this->root . '/project/IdnoPlugins/3D');
        $this->plugin($this->root . '/direct/Fine');

        $found = $this->discover(['directloadplugins' => ['Not/Fine' => $this->root . '/direct/Fine', 'x-y' => $this->root . '/direct/Fine']]);

        $this->assertSame([], array_keys($found));
    }

    /** Catches: a stray folder (assets, a half-copied plugin) taken for a plugin whose services the site then tries to load. */
    public function testAFolderWithoutMainIsNotAPlugin(): void
    {
        mkdir($this->root . '/project/IdnoPlugins/Stray/Service', 0777, true);
        mkdir($this->root . '/external/IdnoPlugins/AlsoStray', 0777, true);
        $this->plugin($this->root . '/project/IdnoPlugins/Real');

        $found = $this->discover(['external_plugin_path' => $this->root . '/external']);

        $this->assertSame(['Real'], array_keys($found));
    }
}
