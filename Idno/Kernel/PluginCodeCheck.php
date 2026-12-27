<?php

declare(strict_types=1);

namespace Idno\Kernel;

use Idno\Http\Page\LogText;

/**
 * Whether a plugin's controllers, services and commands load, checked before the container is built from them, so that a plugin
 * whose code does not load is left out (with the reason) instead of failing the build of the whole site.
 *
 * Each PHP file under the plugin's InstalledPlugins::SERVICE_DIRECTORIES must declare the class its path names, loaded through the
 * autoloaders (never with `require`, which would declare a class twice when a process builds a second container), with its parent
 * and interfaces; and every attribute on the class, its methods, their parameters and its properties must instantiate (a misspelled
 * argument of `#[Route]` or `#[AsEventListener]` would otherwise fail the build before any plugin could be left out), and the route of
 * every `#[Route]` must compile (`PluginRouteCheck`: otherwise compiling the site's routes would fail on every page). An attribute
 * whose class does not exist is not looked at: nothing instantiates it.
 *
 * A file that failed once fails again for the rest of the process (a second container build would otherwise find its class declared
 * and pass it).
 *
 * Some errors stop PHP while a class is loaded, and cannot be caught: a method that does not match the parent's or the interface's,
 * a class that extends a final class or leaves an abstract method unimplemented, a readonly property without a type, a method or a
 * class declared twice. Given a record directory (config/services.php passes `<kernel cache dir>/plugin-check`), the file about to be
 * loaded is written to `<directory>/<plugin name>`, under an exclusive lock, and the record is removed once the check is over. When PHP
 * stops during the check, a shutdown function looks at the error (on the web the fatal error page, whose shutdown function runs first
 * and ends the process, calls it): one in a file inside the plugin's folder marks the record `fatal`, and the next check sets the
 * plugin aside, with a reason that names the file; one elsewhere (memory or time running out in the site's own code) removes the
 * record. A process killed outright runs no shutdown function and leaves the record unmarked: the next check loads the plugin once
 * more, and sets it aside only if that process stops too. Running out of memory or time inside the plugin's own file, and a stop with
 * no fatal error (`exit` in a plugin's file), count as such a stop. The cache directory is keyed on the plugin's controllers, services, commands, Main.php and plugin.ini
 * (CodeFingerprint), so a changed plugin is tried again; clearing the cache, or deleting the record, does too. A process that finds the
 * record locked waits for the other process's check; one that finds a record its writer has just removed starts again, so two requests
 * building the container at once never count as a stop. A record this process may not change (another system user wrote it) is still
 * read, and honoured when it sets the plugin aside.
 */
final class PluginCodeCheck
{
    /** The longest reason, in bytes: it is shown to the site's administrator and written to the log. */
    private const MAX_REASON = 300;

    /** The errors that stop PHP. */
    private const FATAL = E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_PARSE | E_USER_ERROR;

    /** @var array<string, string> real path of a file that failed in this process => the reason */
    private static array $failed = [];

    /**
     * The check under way, for the shutdown function: the record's handle and path, the plugin's folder, the file loading.
     *
     * @var array{handle: resource, record: string, directory: string, path: string}|null
     */
    private static ?array $checking = null;

    private static bool $watching = false;

    /**
     * Loads every class of the plugin's controllers, services and commands and reports the first that does not load.
     * The container build calls this once per plugin, for example `PluginCodeCheck::check($plugin, $cacheDir . '/plugin-check')`.
     *
     * @param string|null $recordDirectory where to record the file being loaded, so that a plugin whose file stops PHP is set aside by
     *                                     the next check; null checks without a record
     *
     * @return string|null why the plugin cannot be loaded, written for the site's administrator; null when every class and attribute loads
     */
    public static function check(InstalledPlugin $plugin, ?string $recordDirectory = null): ?string
    {
        if ($recordDirectory === null) {
            return self::checkFiles($plugin, null);
        }
        if (!is_dir($recordDirectory) && !@mkdir($recordDirectory, 0775, true) && !is_dir($recordDirectory)) {
            return self::checkFiles($plugin, null);
        }
        $record = $recordDirectory . '/' . $plugin->name;
        // A few attempts: each restart means another process finished its check of this plugin in between.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $handle = @fopen($record, 'c+');
            if ($handle === false) {
                $left = @file_get_contents($record);

                return (is_string($left) ? self::verdict($left) : null) ?? self::checkFiles($plugin, null);
            }
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);
                break;
            }
            clearstatcache(true, $record);
            $onDisk = @stat($record);
            $open = fstat($handle);
            if ($onDisk === false || $open === false || $onDisk['ino'] !== $open['ino'] || $onDisk['dev'] !== $open['dev']) {
                // The process that held the lock finished and removed the record: this handle is of a file no longer there.
                flock($handle, LOCK_UN);
                fclose($handle);
                continue;
            }
            $left = (string) stream_get_contents($handle, -1, 0);
            $verdict = self::verdict($left);
            if ($verdict !== null) {
                flock($handle, LOCK_UN);
                fclose($handle);

                return $verdict;
            }
            // An unmarked record: the last process to check the plugin was stopped without an error. This is the one retry.
            $try = $left === '' ? 1 : 2;
            self::$checking = ['handle' => $handle, 'record' => $record, 'directory' => $plugin->directory, 'path' => ''];
            if (!self::$watching) {
                register_shutdown_function(self::stopped(...));
                self::$watching = true;
            }
            try {
                $reason = self::checkFiles($plugin, static function (string $path) use ($handle, $try): void {
                    if (self::$checking !== null) {
                        self::$checking['path'] = $path;
                    }
                    self::write($handle, $try . ' ' . $path);
                });
            } finally {
                self::$checking = null;
                // Emptied first: a record that cannot be removed then sets nothing aside.
                ftruncate($handle, 0);
                @unlink($record);
                flock($handle, LOCK_UN);
                fclose($handle);
            }

            return $reason;
        }

        return self::checkFiles($plugin, null);
    }

    /**
     * Why a record sets its plugin aside, or null when it does not: empty, or one unmarked stop (which earns a retry).
     */
    private static function verdict(string $left): ?string
    {
        [$mark, $path] = array_pad(explode(' ', $left, 2), 2, '');
        $again = ' The plugin is tried again when its controllers, services, commands, Main.php or plugin.ini change, or when the site\'s '
            . 'cache (var/cache) is cleared.';
        if ($mark === 'fatal') {
            return self::bounded(sprintf('Loading %s stopped PHP (see the PHP error log).', $path) . $again);
        }
        if ($mark === '2') {
            return self::bounded(sprintf('PHP stopped twice in a row while %s was loaded (see the PHP error log).', $path) . $again);
        }

        return null;
    }

    /**
     * Run when PHP stops, by a shutdown function this class registers, and by the fatal error page's (which index.php registers first and
     * which ends the process). A check under way that stopped:
     * - with a fatal error in a file outside the plugin's folder (memory or time running out in the site's own code): the record is removed;
     * - with one inside it: the record is marked `fatal`, unless that file ran out of memory or time;
     * - without a fatal error (`exit` in a plugin's file), or out of memory or time inside the plugin: the record is kept unmarked, and the
     *   next check is the one retry.
     */
    public static function stopped(): void
    {
        $checking = self::$checking;
        if ($checking === null) {
            return;
        }
        self::$checking = null;
        $error = error_get_last();
        if ($error === null || ($error['type'] & self::FATAL) === 0) {
            return;
        }
        if (!self::inside($error['file'], $checking['directory'])) {
            ftruncate($checking['handle'], 0);
            @unlink($checking['record']);

            return;
        }
        foreach (['Allowed memory size', 'Out of memory', 'Maximum execution time'] as $outOfResources) {
            if (str_starts_with($error['message'], $outOfResources)) {
                return;
            }
        }
        self::write($checking['handle'], 'fatal ' . $checking['path']);
    }

    /**
     * Whether a file lies inside a directory (symbolic links resolved when the file exists).
     */
    private static function inside(string $file, string $directory): bool
    {
        $real = realpath($file);

        return str_starts_with($real !== false ? $real : $file, $directory . DIRECTORY_SEPARATOR);
    }

    /**
     * Replaces the content of the record file with a line, and flushes it so it survives a fatal error.
     *
     * @param resource $handle the open record file
     * @param string $content the line that becomes the whole content
     */
    private static function write($handle, string $content): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $content);
        fflush($handle);
    }

    /**
     * Loads each class file in the plugin's service directories and checks it, stopping at the first that fails.
     * A failure is remembered for the rest of the process, by file.
     *
     * @param \Closure(string): void|null $loading told the plugin-relative path of each file before it is loaded
     */
    private static function checkFiles(InstalledPlugin $plugin, ?\Closure $loading): ?string
    {
        foreach (InstalledPlugins::SERVICE_DIRECTORIES as $directory) {
            foreach (self::phpFiles($plugin->directory . '/' . $directory) as $file) {
                $path = substr($file, strlen($plugin->directory) + 1);
                $class = 'IdnoPlugins\\' . $plugin->name . '\\' . str_replace('/', '\\', substr($path, 0, -4));
                // As Symfony's service loader: a file whose path is not a class name is not a class.
                if (!preg_match('/\A[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+(?:\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+)*+\z/', $class)) {
                    continue;
                }
                $real = realpath($file);
                $key = $real !== false ? $real : $file;
                if (isset(self::$failed[$key])) {
                    return self::$failed[$key];
                }
                if ($loading !== null) {
                    $loading($path);
                }
                $reason = self::checkClass($class, $file, $path);
                if ($reason !== null) {
                    return self::$failed[$key] = self::bounded($reason);
                }
            }
        }

        return null;
    }

    /**
     * Loads a class and builds the attributes on it, its properties, methods and parameters, and checks its routes.
     *
     * @param string $class the class name the file's path implies
     * @param string $file the full path of the file
     * @param string $path the file's path relative to the plugin, as shown in the reason
     * @return string|null why the class cannot be used, or null when it can
     */
    private static function checkClass(string $class, string $file, string $path): ?string
    {
        try {
            if (!self::declared($class, false)) {
                // A file already loaded in this process that did not declare the class would be loaded again by an autoloader that
                // uses `include` (Composer's), declaring its other class twice.
                $real = realpath($file);
                if ($real !== false && in_array($real, get_included_files(), true)) {
                    return sprintf('%s does not declare %s.', $path, $class);
                }
                // A missing parent class or interface is an \Error thrown here.
                if (!self::declared($class, true)) {
                    return sprintf('%s does not declare %s.', $path, $class);
                }
            }
            $reflection = new \ReflectionClass($class);
            self::instantiateAttributes($reflection);
            foreach ($reflection->getProperties() as $property) {
                self::instantiateAttributes($property);
            }
            foreach ($reflection->getMethods() as $method) {
                self::instantiateAttributes($method);
                foreach ($method->getParameters() as $parameter) {
                    self::instantiateAttributes($parameter);
                }
            }
            $reason = PluginRouteCheck::reasonForClass($reflection);
            if ($reason !== null) {
                throw new \InvalidArgumentException($reason);
            }
        } catch (\Throwable $e) {
            return sprintf('%s could not be loaded: %s', $path, $e->getMessage());
        }

        return null;
    }

    /**
     * Builds each attribute of a reflected element (so a broken one throws), and checks that a route attribute compiles.
     *
     * @param \ReflectionClass|\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $reflection the element whose attributes are built
     * @throws \InvalidArgumentException when a route attribute is one Symfony could not compile
     */
    private static function instantiateAttributes(\ReflectionClass|\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $reflection): void
    {
        foreach ($reflection->getAttributes() as $attribute) {
            if (class_exists($attribute->getName())) {
                $instance = $attribute->newInstance();
                // A route Symfony could not compile would stop every page of the site when the routes are compiled together.
                if ($instance instanceof \Symfony\Component\Routing\Attribute\Route) {
                    $reason = PluginRouteCheck::reasonForAttribute($instance);
                    if ($reason !== null) {
                        throw new \InvalidArgumentException($reason);
                    }
                }
            }
        }
    }

    /**
     * Whether a class, interface, trait or enum of this name exists.
     *
     * @param string $class the name to look for
     * @param bool $autoload whether to ask the autoloaders (which loads the file) for a class; interfaces, traits and enums are never autoloaded
     */
    private static function declared(string $class, bool $autoload): bool
    {
        // Only the first asks the autoloaders: the class is then declared, or its file loaded, whatever it is.
        return class_exists($class, $autoload) || interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false);
    }

    /**
     * The PHP files under $root, sorted (none if it is not a directory or cannot be read).
     *
     * @return list<string> the full paths of the files, in sorted order
     */
    private static function phpFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $files = [];
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        } catch (\UnexpectedValueException) {
            return [];
        }
        sort($files);

        return $files;
    }

    /**
     * The reason with control characters replaced, cut to the longest length that is kept (with `...` at the end when it was cut).
     */
    private static function bounded(string $reason): string
    {
        $reason = LogText::plain($reason);

        return strlen($reason) > self::MAX_REASON ? mb_strcut($reason, 0, self::MAX_REASON - 3, 'UTF-8') . '...' : $reason;
    }
}
