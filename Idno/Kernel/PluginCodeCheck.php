<?php

declare(strict_types=1);

namespace Idno\Kernel;

/**
 * Whether a plugin's controllers, services and commands load, checked before the container is built from them, so that a plugin
 * whose code does not load is left out (with the reason) instead of failing the build of the whole site.
 *
 * Each PHP file under the plugin's InstalledPlugins::SERVICE_DIRECTORIES must declare the class its path names, loaded through the
 * autoloaders (never with `require`, which would declare a class twice when a process builds a second container), with its parent
 * and interfaces; and every attribute on the class, its methods, their parameters and its properties must instantiate (a misspelled
 * argument of `#[Route]` or `#[AsEventListener]` would otherwise fail the build before any plugin could be left out). An attribute
 * whose class does not exist is not looked at: nothing instantiates it.
 *
 * A file that failed once fails again for the rest of the process (a second container build would otherwise find its class declared
 * and pass it).
 *
 * Some errors stop PHP while a class is loaded, and cannot be caught: a method that does not match the parent's or the interface's,
 * a class that extends a final class or leaves an abstract method unimplemented, a readonly property without a type, a method or a
 * class declared twice. Given a record directory (config/services.php passes `<kernel cache dir>/plugin-check`), the file about to be
 * loaded is written to `<directory>/<plugin name>`, under an exclusive lock, and the record is removed once the check is over. A record
 * left there by a process that stopped means that file stopped PHP: the plugin is then not loaded again, and the reason says so. The
 * cache directory is keyed on the plugins' files (CodeFingerprint), so a changed plugin is tried again; deleting the record does too.
 * A process that finds the record locked waits for the other process's check; one that finds a record its writer has just removed
 * starts again, so two requests building the container at once never set aside a healthy plugin.
 */
final class PluginCodeCheck
{
    /** The longest reason, in bytes: it is shown to the site's administrator and written to the log. */
    private const MAX_REASON = 300;

    /** @var array<string, string> real path of a file that failed in this process => the reason */
    private static array $failed = [];

    /**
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
        if (!is_dir($recordDirectory) && !@mkdir($recordDirectory, 0700, true) && !is_dir($recordDirectory)) {
            return self::checkFiles($plugin, null);
        }
        $record = $recordDirectory . '/' . $plugin->name;
        // A few attempts: each restart means another process finished its check of this plugin in between.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $handle = @fopen($record, 'c+');
            if ($handle === false) {
                break;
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
            if ($left !== '') {
                flock($handle, LOCK_UN);
                fclose($handle);

                return self::bounded(sprintf(
                    'Loading %s stopped PHP (see the PHP error log). The plugin is tried again when its files change, or when %s is deleted.',
                    $left,
                    $record
                ));
            }
            try {
                $reason = self::checkFiles($plugin, static function (string $path) use ($handle): void {
                    ftruncate($handle, 0);
                    rewind($handle);
                    fwrite($handle, $path);
                    fflush($handle);
                });
            } finally {
                @unlink($record);
                flock($handle, LOCK_UN);
                fclose($handle);
            }

            return $reason;
        }

        return self::checkFiles($plugin, null);
    }

    /**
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
        } catch (\Throwable $e) {
            return sprintf('%s could not be loaded: %s', $path, $e->getMessage());
        }

        return null;
    }

    private static function instantiateAttributes(\ReflectionClass|\ReflectionMethod|\ReflectionProperty|\ReflectionParameter $reflection): void
    {
        foreach ($reflection->getAttributes() as $attribute) {
            if (class_exists($attribute->getName())) {
                $attribute->newInstance();
            }
        }
    }

    private static function declared(string $class, bool $autoload): bool
    {
        // Only the first asks the autoloaders: the class is then declared, or its file loaded, whatever it is.
        return class_exists($class, $autoload) || interface_exists($class, false) || trait_exists($class, false) || enum_exists($class, false);
    }

    /**
     * The PHP files under $root, sorted (none if it is not a directory or cannot be read).
     *
     * @return list<string>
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

    private static function bounded(string $reason): string
    {
        $reason = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $reason);

        return strlen($reason) > self::MAX_REASON ? mb_strcut($reason, 0, self::MAX_REASON - 3, 'UTF-8') . '...' : $reason;
    }
}
