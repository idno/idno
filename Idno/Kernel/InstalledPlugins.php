<?php

declare(strict_types=1);

namespace Idno\Kernel;

use Idno\Config\BootConfig;
use Idno\Config\LegacyConfigLoader;

/**
 * The one list of the plugins whose code is on disk: what the container loads services from, what the code fingerprint covers,
 * what the plugin autoloader maps, in the order the legacy loader (`Idno\Core\Plugins::init()`) loads them.
 *
 * A plugin is a folder with a `Main.php`, named `[A-Za-z][A-Za-z0-9]*` (a namespace segment), found in this order, a name found earlier winning:
 * the checkout's `IdnoPlugins/<Name>/`, then `<external_plugin_path>/IdnoPlugins/<Name>/`, then each `Name => folder`
 * of the server's `directloadplugins`. Both settings are read from the boot configuration only (config.ini and the
 * environment), never from the settings stored in the database. The list is of installed plugins, not enabled ones.
 */
final class InstalledPlugins
{
    /**
     * The folders of a plugin whose classes are services (controllers, services, commands): nothing else in a plugin is.
     *
     * @var list<string>
     */
    public const SERVICE_DIRECTORIES = ['Http', 'Console', 'Service'];

    private const NAME = '/\A[A-Za-z][A-Za-z0-9]*\z/';

    /**
     * Finds the plugins installed under $projectDir, in the order the site loads them. A folder without a `Main.php`
     * or with a name that is not a valid namespace segment is not a plugin and is left out.
     *
     * @param BootConfig|null $boot the boot configuration; null reads it from config.ini and the process's environment
     *
     * @return list<InstalledPlugin> The plugins found, from the checkout first, then external ones, then directly loaded ones; the first folder with a name wins
     */
    public static function discover(string $projectDir, ?BootConfig $boot = null): array
    {
        $boot ??= LegacyConfigLoader::fromGlobals($projectDir);
        $found = [];

        foreach (self::folders($projectDir . '/IdnoPlugins') as $name => $directory) {
            $found[$name] = new InstalledPlugin($name, $directory, 'checkout');
        }

        $external = $boot->get('external_plugin_path');
        if (is_string($external) && $external !== '') {
            foreach (self::folders(rtrim($external, '/') . '/IdnoPlugins') as $name => $directory) {
                $found[$name] ??= new InstalledPlugin($name, $directory, 'external');
            }
        }

        $direct = $boot->get('directloadplugins');
        if (is_array($direct)) {
            foreach ($direct as $name => $folder) {
                if (!is_string($name) || !preg_match(self::NAME, $name) || isset($found[$name]) || !is_string($folder) || $folder === '') {
                    continue;
                }
                $directory = self::pluginDirectory($folder);
                if ($directory !== null) {
                    $found[$name] = new InstalledPlugin($name, $directory, 'direct');
                }
            }
        }

        return array_values($found);
    }

    /**
     * The checkout's console plugins: each folder of `ConsolePlugins/` named `[A-Za-z][A-Za-z0-9]*`.
     *
     * @return list<InstalledPlugin> One entry for each console plugin folder, with origin `console`
     */
    public static function consolePlugins(string $projectDir): array
    {
        $found = [];
        foreach (self::names($projectDir . '/ConsolePlugins') as $name) {
            $directory = realpath($projectDir . '/ConsolePlugins/' . $name);
            if ($directory !== false && is_dir($directory)) {
                $found[] = new InstalledPlugin($name, $directory, 'console');
            }
        }

        return $found;
    }

    /**
     * The plugin folders under $parent, by name, sorted.
     *
     * @return array<string, string> The real path of each plugin folder, keyed by plugin name
     */
    private static function folders(string $parent): array
    {
        $folders = [];
        foreach (self::names($parent) as $name) {
            $directory = self::pluginDirectory($parent . '/' . $name);
            if ($directory !== null) {
                $folders[$name] = $directory;
            }
        }

        return $folders;
    }

    /**
     * The entries of $parent whose names a plugin may have, sorted.
     *
     * @return list<string> The entry names that are valid plugin names; empty when the folder is missing or cannot be read
     */
    private static function names(string $parent): array
    {
        if (!is_dir($parent)) {
            return [];
        }
        $entries = @scandir($parent);
        if ($entries === false) {
            return [];
        }

        return array_values(array_filter($entries, static fn (string $entry): bool => preg_match(self::NAME, $entry) === 1));
    }

    /**
     * The real path of $folder when it holds a plugin (a `Main.php`), else null.
     */
    private static function pluginDirectory(string $folder): ?string
    {
        $directory = realpath($folder);
        if ($directory === false || !is_dir($directory) || !is_file($directory . '/Main.php')) {
            return null;
        }

        return $directory;
    }
}
