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
 * What it cannot catch: a fatal error that loading the file raises and that is not a \Throwable (a class declared twice, in two files
 * of the plugin, is one).
 */
final class PluginCodeCheck
{
    /** The longest reason, in bytes: it is shown to the site's administrator and written to the log. */
    private const MAX_REASON = 300;

    /**
     * @return string|null why the plugin cannot be loaded, written for the site's administrator; null when every class and attribute loads
     */
    public static function check(InstalledPlugin $plugin): ?string
    {
        foreach (InstalledPlugins::SERVICE_DIRECTORIES as $directory) {
            foreach (self::phpFiles($plugin->directory . '/' . $directory) as $file) {
                $path = substr($file, strlen($plugin->directory) + 1);
                $class = 'IdnoPlugins\\' . $plugin->name . '\\' . str_replace('/', '\\', substr($path, 0, -4));
                // As Symfony's service loader: a file whose path is not a class name is not a class.
                if (!preg_match('/\A[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+(?:\\\\[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*+)*+\z/', $class)) {
                    continue;
                }
                $reason = self::checkClass($class, $file, $path);
                if ($reason !== null) {
                    return self::bounded($reason);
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
                if (!self::declared($class, true)) {
                    return sprintf('%s does not declare %s.', $path, $class);
                }
            }
            $reflection = new \ReflectionClass($class);
            $parent = $reflection->getParentClass();
            if ($parent !== false && !self::declared($parent->getName(), false)) {
                return sprintf('%s extends %s, which does not exist.', $path, $parent->getName());
            }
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
