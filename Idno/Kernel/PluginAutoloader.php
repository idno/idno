<?php

declare(strict_types=1);

namespace Idno\Kernel;

/**
 * Loads the classes of plugins outside the checkout. Composer maps `IdnoPlugins\` to the checkout's `IdnoPlugins/` only;
 * this maps `IdnoPlugins\<Name>\` to the folder of each plugin InstalledPlugins found under the server's
 * `external_plugin_path` or `directloadplugins`, the PSR-4 way. A checkout plugin is left to Composer, which is asked
 * first, so a folder outside the checkout never replaces one the checkout ships.
 */
final class PluginAutoloader
{
    /** @var array<string, string> plugin name => folder */
    private static array $folders = [];

    private static bool $registered = false;

    /**
     * Adds the plugins outside the checkout to the loader, registering it the first time. Calling it again (another kernel
     * in the same process) adds only names it does not know yet: a name keeps the folder it was first given.
     *
     * @param list<InstalledPlugin> $plugins The installed plugins; only those with the origin `external` or `direct` are added
     */
    public static function register(array $plugins): void
    {
        foreach ($plugins as $plugin) {
            if ($plugin->origin !== 'external' && $plugin->origin !== 'direct') {
                continue;
            }
            self::$folders[$plugin->name] ??= $plugin->directory;
        }
        if (!self::$registered) {
            spl_autoload_register(self::load(...));
            self::$registered = true;
        }
    }

    /**
     * Loads a class of an `IdnoPlugins\\<Name>\\...` namespace from the folder registered for that plugin, when its file exists.
     */
    private static function load(string $class): void
    {
        if (!str_starts_with($class, 'IdnoPlugins\\')) {
            return;
        }
        $parts = explode('\\', $class);
        if (count($parts) < 3 || !isset(self::$folders[$parts[1]])) {
            return;
        }
        $relative = implode('/', array_slice($parts, 2));
        if (!preg_match('/\A[A-Za-z0-9_\/]+\z/', $relative)) {
            return;
        }
        $file = self::$folders[$parts[1]] . '/' . $relative . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}
