<?php

declare(strict_types=1);

namespace Tests\Unit\Install;

use Idno\Install\ConfigFile;
use Idno\Install\DatabaseChoice;
use Idno\Install\InstallPaths;

/**
 * The installer's database choice and configuration file on a root of the test's own, with a say in
 * whether the SQLite module counts as loaded.
 */
final class InstallerUnderTest
{
    private readonly InstallPaths $paths;
    private readonly DatabaseChoice $choice;

    /**
     * Sets up the installer's paths for a root directory, and the database choice with a say on whether SQLite counts as loaded.
     *
     * @param string $root The installation's root directory.
     * @param bool $sqliteLoaded Whether the SQLite module counts as loaded; any other module is looked up for real.
     */
    public function __construct(string $root, bool $sqliteLoaded = true)
    {
        $this->paths = new InstallPaths($root);
        $this->choice = new DatabaseChoice($this->paths, static fn (string $module): bool => $module === 'pdo_sqlite' ? $sqliteLoaded : extension_loaded($module));
    }

    /**
     * The connection settings the choice of a database and the form's input give.
     *
     * @param string $database The database the person chose.
     * @param array<string, mixed> $input The fields of the form.
     * @return array<string, string> The settings by name.
     */
    public function params(string $database, array $input): array
    {
        return $this->choice->params($database, $input);
    }

    /**
     * The text of the configuration file for the settings.
     *
     * @param array<string, mixed> $params The settings by name.
     */
    public function config(array $params): string
    {
        return (new ConfigFile($this->paths))->build($params);
    }

    /**
     * Checks that every setting can be written to the configuration file.
     *
     * @param array<string, mixed> $params The settings by name.
     */
    public function assertWritableConfigValues(array $params): void
    {
        (new ConfigFile($this->paths))->assertWritable($params);
    }

    /**
     * The absolute path of the SQLite database file for a path the person gave; an empty path gives the default, and a path that is refused throws.
     *
     * @param string $path The path as entered.
     * @return string The absolute path of the database file.
     */
    public function path(string $path): string
    {
        return $this->choice->sqlitePath($path);
    }

    /** The absolute path of the SQLite file when none is given. */
    public function defaultSqlitePath(): string
    {
        return $this->paths->sqliteFile();
    }

    /**
     * The kind of database a choice names: `sqlite` or `mysql` (MongoDB is refused with an exception).
     *
     * @param string $database The database the person chose.
     * @return string The kind: `sqlite` or `mysql`.
     */
    public static function type(string $database): string
    {
        return DatabaseChoice::type($database);
    }
}
