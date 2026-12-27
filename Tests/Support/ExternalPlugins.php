<?php

declare(strict_types=1);

namespace Tests\Support;

use Idno\Core\Idno;

/**
 * For a PrivateSiteTestCase whose site has plugins of its own: a temporary `external_plugin_path` (pass externalPluginPath() as
 * IDNO_EXTERNAL_PLUGIN_PATH in siteEnvironment()), the plugins written into it, and the containers the site compiled for them, which
 * removeExternalPlugins() deletes with the folder so that the cache directory does not fill up across runs.
 */
trait ExternalPlugins
{
    private string $externalPluginPath = '';

    /** @var list<string> the cache directories of the containers the site compiled for its plugins */
    private array $siteContainers = [];

    /** The temporary folder that holds the external plugins, made on first use. */
    protected function externalPluginPath(): string
    {
        if ($this->externalPluginPath === '') {
            $this->externalPluginPath = sys_get_temp_dir() . '/idno-plugins-' . bin2hex(random_bytes(6));
            mkdir($this->externalPluginPath . '/IdnoPlugins', 0777, true);
        }

        return $this->externalPluginPath;
    }

    /**
     * Writes a plugin (its `Main.php`, and $files, path => code) into the external plugin folder.
     *
     * @param array<string, string> $files the plugin's other files: each path inside the plugin folder, and the code to write there
     */
    protected function writePlugin(string $name, array $files): void
    {
        $directory = $this->externalPluginPath() . '/IdnoPlugins/' . $name;
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }
        file_put_contents($directory . '/Main.php', "<?php\nnamespace IdnoPlugins\\{$name} { class Main extends \\Idno\\Common\\Plugin {} }\n");
        foreach ($files as $path => $code) {
            if (!is_dir(dirname($directory . '/' . $path))) {
                mkdir(dirname($directory . '/' . $path), 0777, true);
            }
            file_put_contents($directory . '/' . $path, $code);
        }
    }

    /**
     * The site's container parameter $name, read in a process of the site (which compiles the site's container if its plugins changed).
     * The container's cache directory is noted for removeExternalPlugins(), unless it is the one this test process runs on.
     */
    protected function siteParameter(string $name): mixed
    {
        $out = $this->runInSite('$container = \Idno\Core\Idno::container();' . "\n"
        . 'return [$container->getParameter(\'kernel.cache_dir\'), $container->getParameter(' . $this->literal($name) . ')];');
        $this->noteSiteContainer((string) $out[0]);

        return $out[1];
    }

    /** Remembers a container cache directory for removal, unless it is empty, already noted, or the one this test process runs on. */
    protected function noteSiteContainer(string $directory): void
    {
        $own = Idno::container();
        $ownDirectory = method_exists($own, 'getParameter') ? $own->getParameter('kernel.cache_dir') : null;
        if ($directory !== '' && $directory !== $ownDirectory && !in_array($directory, $this->siteContainers, true)) {
            $this->siteContainers[] = $directory;
        }
    }

    /** Deletes the external plugin folder and the cache directories of the containers compiled for it. */
    protected function removeExternalPlugins(): void
    {
        foreach ([...$this->siteContainers, $this->externalPluginPath] as $directory) {
            if ($directory === '' || !is_dir($directory)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $file) {
                $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($directory);
        }
        $this->siteContainers = [];
        $this->externalPluginPath = '';
    }
}
