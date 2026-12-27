<?php

declare(strict_types=1);

namespace Idno\Storage;

/**
 * Translates the legacy database settings into Doctrine DBAL connection parameters.
 *
 * The parameters reproduce the connection the old SQL backend opened (Idno\Data\MySQL's
 * buildConnectionString() and createPDOConnection(), since removed; and the
 * `beanstalk-mysql` mapping in Idno\Legacy\LegacyServiceFactory::db()): the same host, port,
 * database, user and password, the DSN charset `utf8mb4` (UTF-8 in full: the schema's search text
 * and indexed values are utf8mb4, so a four-byte character such as an emoji reaches them intact)
 * and the same PDO attributes. Nothing is "improved": the connection must
 * behave exactly like the legacy one, session variables included.
 *
 * This class is a static helper, not a container service (see config/services.php).
 */
final class ConnectionParameters
{
    /** The settings the legacy Config falls back to when the configuration does not set them. */
    private const LEGACY_DEFAULTS = ['database' => 'mysql', 'dbname' => 'idno'];

    /** What the legacy Idno::componentFactory() loads a database backend as (see backendClass()). */
    private const LEGACY_BACKEND_BASE = 'Idno\\Core\\DataConcierge';
    private const LEGACY_BACKEND_NAMESPACE = 'Idno\\Data\\';
    private const LEGACY_SQL_BACKEND = 'Idno\\Data\\MySQL';

    /**
     * The name of an SQLite database file: letters, digits, dots, underscores and dashes, ending in
     * the lower-case suffix `.sqlite`. That suffix is the one every shipped web-server configuration
     * refuses to serve and PHP never executes (the Apache rules match it case-sensitively), so a
     * database file can be neither fetched nor run through the site. The installers and
     * fromLegacyConfig() share this rule.
     */
    public const SQLITE_FILE_NAME = '/^[A-Za-z0-9._-]+\.sqlite\z/';

    /**
     * Whether the last segment (after a slash or a backslash) of an SQLite database path is a name
     * the site may create a database under (SQLITE_FILE_NAME).
     */
    public static function isSqliteFileName(string $path): bool
    {
        // A Windows drive (`c:idno.sqlite`) is not part of the name.
        $segments = preg_split('#[/\\\\]#', (string) preg_replace('#^[A-Za-z]:#', '', $path)) ?: [];

        return preg_match(self::SQLITE_FILE_NAME, (string) end($segments)) === 1;
    }

    /** The DBAL parameters that identify the database; fromLegacyConfig() sets every one it needs. */
    public const IDENTITY_KEYS = ['driver', 'driverClass', 'url', 'host', 'port', 'unix_socket', 'dbname', 'user', 'password', 'charset', 'path', 'memory', 'driverOptions'];

    /**
     * Legacy config (BootConfig::all()) and the RDS_* server variables → Doctrine DBAL connection parameters.
     *
     * @param array<string, mixed> $config the boot configuration (BootConfig::all())
     * @param array<string, mixed> $server the RDS_* variables (RDS_HOSTNAME, RDS_USERNAME, RDS_PASSWORD,
     *                                     RDS_PORT, RDS_DB_NAME), read only for `beanstalk-mysql`
     * @param string|null $projectDir the project directory: an SQLite `dbname` that is neither `:memory:`
     *                                nor absolute (a leading `/` or a Windows drive) is a path under it;
     *                                with null a relative path is left as it is
     *
     * @return array<string, mixed> The Doctrine DBAL connection parameters (`driver` and the driver's own keys)
     *
     * @throws \LogicException when an SQLite `dbname` (other than `:memory:` and empty) is not a file name
     *                          ending in `.sqlite` (isSqliteFileName()), or when the configured database is not an SQL database (a site configured for
     *                          MongoDB, or a loadable backend class supplied by a plugin; see driverFamily())
     */
    public static function fromLegacyConfig(array $config, array $server, ?string $projectDir = null): array
    {
        $config += self::LEGACY_DEFAULTS;
        $family = self::driverFamily($config);

        if ($family === 'sqlite') {
            $path = (string) ($config['dbname'] ?? '');
            if ($path === ':memory:') {
                return ['driver' => 'pdo_sqlite', 'memory' => true];
            }
            if ($path !== '' && !self::isSqliteFileName($path)) {
                throw new \LogicException('The SQLite database file named by the setting dbname must have a name that ends in lower case .sqlite exactly (not .SQLite or .Sqlite; letters, digits, dots, underscores and dashes before it), so that web servers never serve or run it. Rename the file and change dbname in config.ini.');
            }
            if ($projectDir !== null && $projectDir !== '' && $path !== '' && !self::isAbsolutePath($path)) {
                $path = rtrim($projectDir, '/\\') . '/' . $path;
            }

            return ['driver' => 'pdo_sqlite', 'path' => $path];
        }
        if ($family !== 'mysql') {
            throw new \LogicException(sprintf(
                'The site\'s database is "%s", which is not an SQL database: there is no DBAL connection for it.',
                is_scalar($config['database']) ? (string) $config['database'] : get_debug_type($config['database']),
            ));
        }

        if (self::name($config) === 'beanstalk-mysql') {
            // A special instance of MySQL for Amazon Elastic Beanstalk (LegacyServiceFactory::db()).
            $config['dbhost'] = $server['RDS_HOSTNAME'] ?? null;
            $config['dbuser'] = $server['RDS_USERNAME'] ?? null;
            $config['dbpass'] = $server['RDS_PASSWORD'] ?? null;
            $config['dbport'] = $server['RDS_PORT'] ?? null;
            if (empty($config['dbname'])) {
                $config['dbname'] = $server['RDS_DB_NAME'] ?? null;
            }
        }

        $params = [
            'driver' => 'pdo_mysql',
            'host' => self::text($config['dbhost'] ?? null),
        ];
        // buildConnectionString() adds the port only when it is set.
        if (!empty($config['dbport'])) {
            $params['port'] = (int) $config['dbport'];
        }

        return $params + [
            'dbname' => self::text($config['dbname'] ?? null),
            'user' => self::text($config['dbuser'] ?? null),
            'password' => self::text($config['dbpass'] ?? null),
            'charset' => 'utf8mb4',
            'driverOptions' => [
                \Pdo\Mysql::ATTR_LOCAL_INFILE => 1,
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ],
        ];
    }

    /**
     * A database URL (`IDNO_DATABASE_URL`) → the legacy settings it sets: `database`, `dbname`, `dbuser`,
     * `dbpass`, `dbhost` and `dbport` (null for one the URL does not carry). The one place that reads it.
     *
     * Every scheme but `sqlite` is read as it always was: the scheme is `database`, the last segment
     * of the path is `dbname`. For `sqlite`, as in Doctrine, the file is the URL's path less ONE leading
     * slash: `sqlite:///data/idno.sqlite` is `data/idno.sqlite` (relative to the project directory, see
     * fromLegacyConfig()), `sqlite:////var/lib/idno.sqlite` is `/var/lib/idno.sqlite` and
     * `sqlite:///:memory:` is `:memory:`.
     *
     * @return array{database: ?string, dbname: string, dbuser: ?string, dbpass: ?string, dbhost: ?string, dbport: ?int} The legacy settings the URL sets, each null when the URL does not carry it
     */
    public static function fromUrl(string $url): array
    {
        if (preg_match('#^sqlite://([^?\#]*)#i', $url, $matches) === 1) {
            return [
                'database' => 'sqlite',
                'dbname' => str_starts_with($matches[1], '/') ? substr($matches[1], 1) : $matches[1],
                'dbuser' => null,
                'dbpass' => null,
                'dbhost' => null,
                'dbport' => null,
            ];
        }

        $parsed = parse_url($url);
        $parsed = is_array($parsed) ? $parsed : [];

        return [
            'database' => $parsed['scheme'] ?? null,
            'dbname' => basename($parsed['path'] ?? ''),
            'dbuser' => $parsed['user'] ?? null,
            'dbpass' => $parsed['pass'] ?? null,
            'dbhost' => $parsed['host'] ?? null,
            'dbport' => $parsed['port'] ?? null,
        ];
    }

    /**
     * What the legacy `database` value means: 'mysql' | 'sqlite' | 'mongo' | 'other'. This is the one
     * place that decides it, for the legacy db() service (Idno\Legacy\LegacyServiceFactory::db()), the
     * DBAL connection (BootConfigConnectionFactory) and the record store (LegacyRecordStoreFactory).
     *
     *  - 'mysql', 'beanstalk-mysql' (case-insensitive, trimmed) → 'mysql'; 'sqlite' → 'sqlite';
     *    'mongo', 'mongodb' → 'mongo', and so is the removed backend's own class name,
     *    `Idno\Data\Mongo` (any case, leading backslash optional, as PHP matched it): a site that
     *    names it must get the MongoDB message, not a MySQL fallback;
     *  - any other value is a backend class name, as the legacy Idno::componentFactory() reads it:
     *    when backendClass() finds a loadable backend class of that name, 'other' (the class is
     *    built as before, and has no DBAL connection or record store);
     *  - otherwise 'mysql': componentFactory() fell back to the old MySQL backend for a name it could
     *    not load, so such a site has always run on MySQL.
     *
     * @param array<string, mixed> $config The boot configuration; its `database` value is what is classified.
     */
    public static function driverFamily(array $config): string
    {
        return match (self::name($config + self::LEGACY_DEFAULTS)) {
            'mysql', 'beanstalk-mysql' => 'mysql',
            'sqlite' => 'sqlite',
            'mongo', 'mongodb', 'idno\\data\\mongo', '\\idno\\data\\mongo' => 'mongo',
            default => self::backendClass($config) === null ? 'mysql' : 'other',
        };
    }

    /**
     * The backend class the legacy Idno::componentFactory() would build for the `database` value,
     * or null when there is none (or when the value is one of the names driverFamily() knows, the removed Idno\Data\Mongo class's name included): such a
     * site is on MySQL. componentFactory() takes the value untrimmed and with its case: first as a
     * full class name that extends the backend base class, then as a class in the backend namespace
     * that does. The old SQL backend, Idno\Data\MySQL (since removed), counts as no class: a
     * site configured with it is on MySQL, as it always was, even where an upgrade by overwriting
     * files has left the old class file behind.
     *
     * Only the names of the legacy classes are used (class_exists(), is_subclass_of()); nothing of
     * the legacy application is called.
     *
     * @param array<string, mixed> $config The boot configuration; its `database` value names the backend.
     */
    public static function backendClass(array $config): ?string
    {
        $database = ($config + self::LEGACY_DEFAULTS)['database'] ?? null;
        if (!is_scalar($database) || in_array(self::name(['database' => $database]), ['mysql', 'beanstalk-mysql', 'sqlite', 'mongo', 'mongodb', 'idno\\data\\mongo', '\\idno\\data\\mongo'], true)) {
            return null;
        }
        $database = (string) $database;
        if ($database === '') {
            return null;
        }

        $class = null;
        if (class_exists($database) && is_subclass_of($database, self::LEGACY_BACKEND_BASE)) {
            $class = $database;
        } elseif (class_exists(self::LEGACY_BACKEND_NAMESPACE . $database) && is_subclass_of(self::LEGACY_BACKEND_NAMESPACE . $database, self::LEGACY_BACKEND_BASE)) {
            $class = self::LEGACY_BACKEND_NAMESPACE . $database;
        }
        if ($class === null || strcasecmp(ltrim($class, '\\'), self::LEGACY_SQL_BACKEND) === 0) {
            return null;
        }

        return $class;
    }

    /**
     * The `database` setting as LegacyServiceFactory::db() reads it.
     *
     * @param array<string, mixed> $config The configuration whose `database` value is read.
     */
    private static function name(array $config): string
    {
        $database = $config['database'] ?? '';

        return is_scalar($database) ? trim(strtolower((string) $database)) : '';
    }

    /** A leading `/` or a Windows drive (`C:\`, `C:/`, `C:`). */
    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:#', $path) === 1;
    }

    /** Returns a number or text as text, and null for any other kind of value. */
    private static function text(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }
}
