<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * The version file the project publishes (`version.idno`: `version = '2.0.1'` and `build = 2026112801`), read from a server this site does not control,
 * and the rule for whether a release is newer than the one installed. Pure: nothing here asks the site or the network.
 */
final class ReleaseVersion
{
    /** A version as the file holds it: two to four numbers and, optionally, a suffix such as `-beta1`. */
    private const VERSION = '/\A[0-9]{1,3}(?:\.[0-9]{1,3}){1,3}(?:-[A-Za-z0-9.]{1,20})?\z/';

    /** The machine version: the day and a count (`2026112801`). */
    private const BUILD = '/\A[0-9]{10}\z/';

    /**
     * The release a version file names, or null when the text is anything else. The values are checked against the two formats and nothing else is
     * kept, so a remote server cannot make the site show or store any other text. The file is read as plain text (no variable is interpolated).
     *
     * @return array{version: string, build: ?string}|null The version, and the build (null when the file has none); null when the text is not a version file
     */
    public static function parse(string $body): ?array
    {
        if ($body === '' || strlen($body) > 4096) {
            return null;
        }
        try {
            $values = @parse_ini_string($body, false, INI_SCANNER_RAW);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($values)) {
            return null;
        }
        $version = self::unquoted($values['version'] ?? null);
        if ($version === null || preg_match(self::VERSION, $version) !== 1) {
            return null;
        }
        $build = self::unquoted($values['build'] ?? null);
        if ($build !== null && preg_match(self::BUILD, $build) !== 1) {
            return null;
        }

        return ['version' => $version, 'build' => $build];
    }

    /**
     * Whether the latest release is newer than the installed one. Where both have a build, the builds decide (they are the machine version: they
     * order releases made on the same day and a final release after its beta); otherwise the version numbers do, a suffix such as `-beta1` counting as
     * older than the same number without one. Nothing to compare is not newer.
     *
     * @param array{version: string, build: ?string} $latest The release the version file names, as `parse()` returns it
     */
    public static function isNewer(string $installedVersion, string $installedBuild, array $latest): bool
    {
        $latestBuild = $latest['build'] ?? null;
        if ($latestBuild !== null && preg_match(self::BUILD, $latestBuild) === 1 && preg_match(self::BUILD, $installedBuild) === 1) {
            return (int) $latestBuild > (int) $installedBuild;
        }
        if (preg_match(self::VERSION, $installedVersion) !== 1 || preg_match(self::VERSION, $latest['version']) !== 1) {
            return false;
        }

        return version_compare($installedVersion, $latest['version'], '<');
    }

    /** The value of a version file entry without its surrounding quotes, or null when it is not text or is empty. */
    private static function unquoted(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === "'" || $value[0] === '"') && $value[strlen($value) - 1] === $value[0]) {
            $value = substr($value, 1, -1);
        }

        return $value === '' ? null : $value;
    }
}
