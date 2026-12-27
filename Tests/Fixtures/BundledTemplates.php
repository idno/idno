<?php

declare(strict_types=1);

namespace Tests\Fixtures;

/**
 * Which template files core and the bundled plugins have, for the tests of their web and mail templates (the types `default`,
 * `email` and `email-text`; not `classic`, which stays, and not the feed, JSON, JSONP, ActivityPub and KML types): the Twig
 * files, and the files of any extension (`files()`) by logical name `<base>:<type>/<name>` (base `core` or `IdnoPlugins/<Name>`),
 * and the bundled plugins (the ones `.gitignore` makes an exception for: a plugin someone put in IdnoPlugins/ is not bundled).
 */
final class BundledTemplates
{
    public const TYPES = ['default', 'email', 'email-text'];

    /**
     * The directories whose templates the tests cover.
     *
     * @param string $projectDirectory The root of the project, where `.gitignore` and `IdnoPlugins/` are.
     * @return list<string> The directories of core and the bundled plugins: the project directory (an empty string), then `IdnoPlugins/<Name>`.
     */
    public static function bases(string $projectDirectory): array
    {
        $bases = [''];
        foreach (self::plugins($projectDirectory) as $name) {
            $bases[] = 'IdnoPlugins/' . $name;
        }

        return $bases;
    }

    /**
     * The bundled plugins, read from the exceptions `.gitignore` makes for them.
     *
     * @param string $projectDirectory The root of the project.
     * @return list<string> The names of the bundled plugins that are there, sorted.
     */
    public static function plugins(string $projectDirectory): array
    {
        $names = [];
        foreach (file($projectDirectory . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('#^!IdnoPlugins/([A-Za-z0-9_]+)/?$#', trim($line), $match) === 1 && is_dir($projectDirectory . '/IdnoPlugins/' . $match[1])) {
                $names[] = $match[1];
            }
        }
        sort($names);

        return $names;
    }

    /**
     * Every template file with an extension, in the three types, in core and the bundled plugins.
     *
     * @param string $projectDirectory The root of the project.
     * @param string $extension The ending of the file names to find, such as `.html.twig`.
     * @return array<string, string> The path of each file, by logical name (`<base>:<type>/<name>`, without the extension), sorted by name.
     */
    public static function files(string $projectDirectory, string $extension): array
    {
        $found = [];
        foreach (self::bases($projectDirectory) as $base) {
            $label = $base === '' ? 'core' : $base;
            foreach (self::TYPES as $type) {
                $directory = $projectDirectory . ($base === '' ? '' : '/' . $base) . '/templates/' . $type;
                if (!is_dir($directory)) {
                    continue;
                }
                $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
                foreach ($iterator as $file) {
                    $path = $file->getPathname();
                    if ($file->isFile() && str_ends_with($path, $extension)) {
                        $found[$label . ':' . $type . '/' . substr($path, strlen($directory) + 1, -strlen($extension))] = $path;
                    }
                }
            }
        }
        ksort($found, SORT_STRING);

        return $found;
    }

    /**
     * The Twig templates: the `.html.twig` files, and the `.txt.twig` files of the `email-text` type.
     *
     * @param string $projectDirectory The root of the project.
     * @return array<string, string> The path of each file, by logical name, sorted by name.
     */
    public static function twigTemplates(string $projectDirectory): array
    {
        $found = self::files($projectDirectory, '.html.twig');
        foreach (self::files($projectDirectory, '.txt.twig') as $logical => $path) {
            if (str_contains($logical, ':email-text/')) {
                $found[$logical] = $path;
            }
        }
        ksort($found, SORT_STRING);

        return $found;
    }
}
