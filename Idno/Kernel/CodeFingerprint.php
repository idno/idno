<?php

declare(strict_types=1);

namespace Idno\Kernel;

/**
 * Identifies the code the compiled container was built from, so that the container is
 * recompiled whenever that code changes, with no cache to clear by hand.
 *
 * It hashes each input file's project-relative path, size and modification time, never
 * its contents, because it runs on every request. It does not depend on where the project
 * is: Idno\Kernel::getCacheDir() mixes in the project directory's real path.
 */
final class CodeFingerprint
{
    /**
     * The directories under Idno/ that the container scans for services (config/services.php).
     * This is the one place the list is defined; add a directory here when the container
     * scans it for services or config/routes.php imports attribute routes from it.
     *
     * @var list<string>
     */
    public const SERVICE_DIRECTORIES = ['Kernel', 'Config', 'Http', 'Console', 'Legacy', 'Storage', 'Upgrade', 'Queue', 'Mail', 'Portability', 'Templating', 'Security', 'Install'];

    /**
     * The files and folders of Idno/Kernel/ (relative to it) that are not services, which config/services.php leaves out of its
     * scan: the compiler passes (Idno\Kernel::build() adds them) and the classes the kernel uses before, or while, the container
     * is built. A class here with a constructor the container cannot autowire would otherwise fail the build.
     *
     * @var list<string>
     */
    public const NOT_SERVICES = [
        'Compiler',
        'DoctrineTrimPass.php',
        'InstalledPlugin.php',
        'InstalledPlugins.php',
        'MessengerTrimPass.php',
        'PluginAutoloader.php',
        'PluginCodeCheck.php',
        'PluginListener.php',
        'PluginRouteCheck.php',
        'RenamedEvents.php',
        'TwigTrimPass.php',
    ];

    /**
     * A short, stable identifier for the code the container is compiled from:
     * 12 lowercase hex characters. Inputs are version.idno, Idno/Kernel.php, the PHP files in config/
     * (except the generated config/reference.php), the PHP files in each scanned
     * directory (unreadable ones are skipped), and vendor/composer/installed.php. Missing inputs are skipped.
     * With the installed plugins given, also their names and where they were found, their Main.php and plugin.ini,
     * and the PHP files in each plugin's InstalledPlugins::SERVICE_DIRECTORIES (by absolute path for a plugin outside the checkout), so that
     * adding, removing or changing a plugin's controllers, services or commands rebuilds the container.
     *
     * PHP caches stat results within a process; a long-running caller that expects to
     * see edits made during its own lifetime must call clearstatcache() first.
     *
     * @param string                $projectDir the project's root directory
     * @param list<InstalledPlugin> $plugins   the installed plugins, whose code counts too
     *
     * @return string The first 12 hex characters of a SHA-1 over the names, sizes and modification times of those files and the plugin names; it changes when any of them does
     */
    public static function compute(string $projectDir, array $plugins = []): string
    {
        $entries = [];

        foreach (['version.idno', 'Idno/Kernel.php', 'vendor/composer/installed.php'] as $file) {
            self::add($entries, $projectDir, $file);
        }

        $directories = ['config'];
        foreach (self::SERVICE_DIRECTORIES as $dir) {
            $directories[] = 'Idno/' . $dir;
        }

        // The bundled console plugins' commands are services too.
        foreach (['BuildLanguage', 'Example', 'Export', 'GhostExport'] as $consolePlugin) {
            $directories[] = 'ConsolePlugins/' . $consolePlugin . '/Console';
        }

        foreach ($directories as $relative) {
            foreach (self::phpFiles($projectDir . '/' . $relative) as $tail) {
                $path = $relative . $tail;
                if ($path === 'config/reference.php') {
                    continue;
                }
                self::add($entries, $projectDir, $path);
            }
        }

        $names = [];
        $realProjectDir = realpath($projectDir);
        foreach ($plugins as $plugin) {
            $names[] = $plugin->name . ':' . $plugin->origin;
            // A plugin in the checkout is keyed by its project-relative path, like the rest: the fingerprint does not depend on
            // where the project is.
            $inCheckout = $realProjectDir !== false && str_starts_with($plugin->directory, $realProjectDir . '/');
            // Main.php and plugin.ini (which carries the version) change with most updates of a plugin.
            foreach (['Main.php', 'plugin.ini'] as $name) {
                $file = $plugin->directory . '/' . $name;
                self::addFile($entries, $inCheckout ? substr($file, strlen($realProjectDir) + 1) : $file, $file);
            }
            foreach (InstalledPlugins::SERVICE_DIRECTORIES as $directory) {
                $root = $plugin->directory . '/' . $directory;
                foreach (self::phpFiles($root) as $tail) {
                    $file = $root . $tail;
                    self::addFile($entries, $inCheckout ? substr($file, strlen($realProjectDir) + 1) : $file, $file);
                }
            }
        }
        sort($names);
        $entries["\0plugins"] = "\0plugins|" . implode(',', $names);

        ksort($entries);

        return substr(sha1(implode("\n", $entries)), 0, 12);
    }

    /**
     * @param array<string, string> $entries    the fingerprint's entries so far, by key; the file is added to them
     * @param string                $projectDir the project's root directory
     * @param string                $relative   the file's path from the root, which is also its key
     */
    private static function add(array &$entries, string $projectDir, string $relative): void
    {
        self::addFile($entries, $relative, $projectDir . '/' . $relative);
    }

    /**
     * @param array<string, string> $entries the fingerprint's entries so far, by key; the file is added to them, unless it is not a file
     *                                       or its size or time cannot be read
     * @param string                $key     the key of the entry
     * @param string                $file    the file's full path
     */
    private static function addFile(array &$entries, string $key, string $file): void
    {
        if (!is_file($file)) {
            return;
        }
        $size = @filesize($file);
        $mtime = @filemtime($file);
        if ($size === false || $mtime === false) {
            return;
        }
        $entries[$key] = $key . '|' . $size . '|' . $mtime;
    }

    /**
     * The PHP files under $root, each as its path after $root (starting with a slash). A root that does not exist or cannot be
     * read gives none; a subdirectory that cannot be read is skipped.
     *
     * @param string $root The directory to scan, without a trailing slash
     *
     * @return list<string> The paths of the PHP files, each after $root and starting with a slash
     */
    private static function phpFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        try {
            // CATCH_GET_CHILD skips a subdirectory that cannot be read instead of throwing.
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
        } catch (\UnexpectedValueException) {
            return []; // The root itself is unreadable: it contributes nothing.
        }
        $files = [];
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = substr($file->getPathname(), strlen($root));
            }
        }

        return $files;
    }
}
