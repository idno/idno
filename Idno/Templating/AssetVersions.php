<?php

declare(strict_types=1);

namespace Idno\Templating;

/**
 * The version of a file the site ships (a stylesheet, a script, a picture), for the `?v=` that `static_url()` adds to its address: a short hash of
 * the file's content, so an address changes exactly when the file does. A cache in front of the site (a CDN, a browser) may keep a copy of
 * an address for as long as it likes, and a changed file is still fetched at once, because its address is new. Core's files and every plugin's
 * (`IdnoPlugins/<Name>/css/...`) are versioned the same way, by where they lie under the site's folder.
 */
final class AssetVersions
{
    /** @var array<string, string> The hash of each file, keyed by its path, modification time and size, so a long-running process sees a changed file. */
    private array $known = [];

    /**
     * @param string $projectDir The site's folder, which the paths given to `versionOf()` are relative to
     */
    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * The version of the file at $path (relative to the site's folder, as `static_url()` takes it), or an empty string when $path is not a plain
     * relative path to a file that is there: an address with a query or a fragment, one that climbs out of the folder, or a file that is not there.
     */
    public function versionOf(string $path): string
    {
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, '\\') || strpbrk($path, '?#') !== false || str_contains($path, '://')) {
            return '';
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' || $segment === '.') {
                return '';
            }
        }

        $file = rtrim($this->projectDir, '/') . '/' . $path;
        $stat = @stat($file);
        if ($stat === false || !is_file($file)) {
            return '';
        }

        $key = $path . '|' . $stat['mtime'] . '|' . $stat['size'];
        if (!isset($this->known[$key])) {
            $hash = @hash_file('xxh3', $file);
            if ($hash === false) {
                return '';
            }
            $this->known[$key] = substr($hash, 0, 10);
        }

        return $this->known[$key];
    }

    /**
     * $url (the address of the file at $path) with `?v=` and the file's version added, or $url as it is when the file has no version.
     */
    public function versioned(string $url, string $path): string
    {
        $version = $this->versionOf($path);

        return $version === '' ? $url : $url . '?v=' . $version;
    }
}
