<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Translation\Message;

/**
 * What a server must have before Idno can be installed on it, checked from facts the caller gives
 * (so that it can be tested): the PHP version, the PHP extensions, the folders the web server must
 * be able to write to, a secure connection and the site being at the top of its domain.
 */
final class ServerChecks
{
    public const PHP_VERSION = '8.4';

    /** The extensions Idno needs whatever the database. */
    public const EXTENSIONS = ['curl', 'date', 'dom', 'gd', 'json', 'libxml', 'mbstring', 'pdo', 'reflection', 'session', 'simplexml', 'openssl'];

    /** At least one of these is needed. */
    public const DATABASE_EXTENSIONS = ['pdo_sqlite', 'pdo_mysql'];

    /**
     * @param InstallPaths $paths The folders the installation writes to, checked for being writable
     * @param array{php?: string, extension?: callable(string): bool, writable?: callable(string): bool, secure?: bool, host?: string, basePath?: string, cacheInTemp?: bool, web?: bool, objectStorage?: bool} $facts
     *        `web` false leaves out what only a browser install needs (a secure connection, the base path); `objectStorage` true means the upload path is
     *        object storage, so the upload folder of this server is not needed
     * @return list<CheckResult> The results of the checks, one for each thing checked
     */
    public static function run(InstallPaths $paths, array $facts = []): array
    {
        $php = $facts['php'] ?? PHP_VERSION;
        $extension = $facts['extension'] ?? static fn (string $name): bool => extension_loaded($name);
        $writable = $facts['writable'] ?? static fn (string $path): bool => is_dir($path) && is_writable($path);
        $web = $facts['web'] ?? true;
        $results = [];

        $results[] = version_compare($php, self::PHP_VERSION, '>=')
            ? new CheckResult('php', CheckResult::OK, Message::of('PHP %s', $php))
            : new CheckResult(
                'php',
                CheckResult::FAIL,
                Message::of('PHP %s', $php),
                Message::of('Idno needs PHP %s or later, and this server runs PHP %s.', self::PHP_VERSION, $php),
                Message::of('In your hosting control panel, look for "PHP version" (sometimes "Select PHP version" or "MultiPHP") and choose %s or later for this domain. If there is no such choice, ask your host to upgrade PHP.', self::PHP_VERSION)
            );

        $missing = array_values(array_filter(self::EXTENSIONS, static fn (string $name): bool => !$extension($name)));
        $databases = array_values(array_filter(self::DATABASE_EXTENSIONS, static fn (string $name): bool => $extension($name)));
        if ($missing === [] && $databases !== []) {
            $results[] = new CheckResult('extensions', CheckResult::OK, Message::of('PHP extensions'));
        } else {
            $needed = $missing;
            $named = array_map(static fn (string $name): Message => Message::verbatim($name), $missing);
            if ($databases === []) {
                $needed[] = 'pdo_sqlite (or pdo_mysql)';
                $named[] = Message::of('pdo_sqlite (or pdo_mysql)');
            }
            $results[] = new CheckResult(
                'extensions',
                CheckResult::FAIL,
                Message::of('PHP extensions'),
                Message::of('Idno needs these PHP extensions, which are not switched on: %s.', Message::joined(...$named)),
                Message::of('In your hosting control panel, look for "PHP extensions" and tick them. On your own server, install the packages for your PHP version, then restart the web server. For example:'),
                'sudo apt install ' . implode(' ', array_map(static fn (string $name): string => 'php-' . self::package($name), $needed === [] ? ['sqlite3'] : array_map(static fn (string $n): string => explode(' ', $n)[0], $needed)))
            );
        }

        $folders = [
            'configuration' => [$paths->configDir(), Message::of('Idno saves its settings in this folder')],
        ];
        // Files kept in object storage are in no folder of this server: the store is checked when the site is saved, not here
        if (empty($facts['objectStorage'])) {
            $folders['uploads'] = [$paths->uploadDir(), Message::of('Idno saves uploaded pictures and files in this folder')];
        } else {
            $results[] = new CheckResult('uploads', CheckResult::OK, Message::of('Uploaded files are kept in object storage'));
        }
        foreach ($folders as $id => [$path, $why]) {
            $results[] = $writable($path)
                ? new CheckResult($id, CheckResult::OK, Message::of('The folder %s can be written to', basename($path)))
                : self::unwritable($id, $path, $why, CheckResult::FAIL, $paths);
        }
        if (in_array('pdo_sqlite', $databases, true)) {
            if ($writable($paths->dataDir())) {
                $results[] = new CheckResult('data', CheckResult::OK, Message::of('The folder %s can be written to', basename($paths->dataDir())));
            } else {
                $results[] = self::unwritable(
                    'data',
                    $paths->dataDir(),
                    in_array('pdo_mysql', $databases, true)
                        ? Message::of('Idno keeps its database in this folder when the database is a file on this server (you can still use a MySQL or MariaDB database)')
                        : Message::of('Idno keeps its database in this folder when the database is a file on this server'),
                    in_array('pdo_mysql', $databases, true) ? CheckResult::WARN : CheckResult::FAIL,
                    $paths
                );
            }
        }
        if (!empty($facts['cacheInTemp'])) {
            $results[] = self::unwritable('var', $paths->root() . '/var', Message::of('Idno keeps prepared files in this folder to be fast; it is using a temporary folder instead, which is slower after each restart'), CheckResult::WARN, $paths);
        }

        if ($web) {
            $host = (string) ($facts['host'] ?? '');
            if (($facts['basePath'] ?? '') !== '') {
                $results[] = new CheckResult(
                    'root',
                    CheckResult::FAIL,
                    Message::of('Idno at the top of its domain'),
                    Message::of('Idno is in a folder of this domain, and it has to be at the top of a domain or subdomain (for example notes.example.com).'),
                    Message::of('In your hosting control panel, create a subdomain and point it at the folder Idno is in, then open that subdomain.')
                );
            }
            if (!empty($facts['secure'])) {
                $results[] = new CheckResult('https', CheckResult::OK, Message::of('Secure connection (HTTPS)'));
            } elseif (SiteAddress::isLocal($host)) {
                $results[] = new CheckResult('https', CheckResult::WARN, Message::of('Secure connection (HTTPS)'), Message::of('This page was loaded without HTTPS. That is fine for trying Idno on your own computer; a site on the internet needs HTTPS.'));
            } else {
                $results[] = new CheckResult(
                    'https',
                    CheckResult::FAIL,
                    Message::of('Secure connection (HTTPS)'),
                    Message::of('This page was loaded without HTTPS, and Idno needs it: without it, passwords can be read on the network.'),
                    Message::of('In your hosting control panel, switch on the free certificate for this domain (often called "SSL" or "Let\'s Encrypt"), then open this page again with https:// at the start of its address. If the address already starts with https://, the server in front of Idno is not saying so: it must send the header X-Forwarded-Proto: https.')
                );
            }
        }

        return $results;
    }

    /**
     * Whether a failed check stops the installation.
     *
     * @param list<CheckResult> $results the results of `run()`
     * @return bool True when at least one check failed, so the installation cannot go on; false otherwise
     */
    public static function blocking(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->state === CheckResult::FAIL) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<CheckResult> $results the results of `run()`
     * @param string            $id      the id of the check to find
     * @return CheckResult|null the result of that check; null when there is none
     */
    public static function find(array $results, string $id): ?CheckResult
    {
        foreach ($results as $result) {
            if ($result->id === $id) {
                return $result;
            }
        }

        return null;
    }

    /**
     * The failed check for a folder the web server cannot write to, with the steps that fix it (they differ when the folder is missing).
     *
     * @param  string       $id    The id of the check
     * @param  string       $path  The folder's path
     * @param  Message      $why   What the folder is for, which starts the explanation of the problem
     * @param  string       $state The state of the result: a failure or a warning
     * @param  InstallPaths $paths The install's paths
     */
    private static function unwritable(string $id, string $path, Message $why, string $state, InstallPaths $paths): CheckResult
    {
        $name = basename($path);
        $exists = is_dir($path);

        return new CheckResult(
            $id,
            $state,
            Message::of('The folder %s can be written to', $name),
            $exists
                ? Message::of('%s, and the web server is not allowed to write to it.', $why)
                : Message::of('%s, and the web server is not allowed to write to it (it does not exist).', $why),
            $exists
                ? Message::of('In your hosting file manager, open the permissions of the folder %s and allow the owner and the group to write (often shown as 775). Or, from a terminal in the folder Idno is in, run this command, replacing www-data with the user your web server runs as:', $name)
                : Message::of('In your hosting file manager, create the folder %s, open its permissions and allow the owner and the group to write (often shown as 775). Or, from a terminal in the folder Idno is in, run this command, replacing www-data with the user your web server runs as:', $name),
            'mkdir -p ' . $name . ' && chown -R www-data ' . $name
        );
    }

    /**
     * The name of the operating system package that provides a PHP extension, which is the extension's own name unless it differs.
     */
    private static function package(string $extension): string
    {
        return match ($extension) {
            'pdo_sqlite' => 'sqlite3',
            'pdo_mysql' => 'mysql',
            'dom', 'simplexml', 'libxml' => 'xml',
            default => $extension,
        };
    }
}
