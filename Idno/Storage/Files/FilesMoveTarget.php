<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use Idno\Exceptions\TechnicalException;

/**
 * The store a site's files are moved to: the settings `FilesystemFactory` builds it from, and the lines of `config.ini` that make the site use it.
 *
 * The place is `--to`: a local directory (absolute) or `s3://bucket/prefix/`. Object storage is reached with the site's own `aws_*` boot settings,
 * or with those named by `IDNO_TARGET_AWS_KEY`, `_SECRET`, `_ENDPOINT`, `_REGION`, `_PATH_STYLE` and `_ACL`, read from the environment: a secret is
 * never an option of a command (the command line is shown in process lists and kept in shell history). Whoever names the target's own `KEY`,
 * `SECRET` or `ENDPOINT` names a service of its own: then NO `aws_*` setting of the site is carried over (the site's key must never be sent to
 * another service, nor another service's address used with the site's key), and the target's settings are those variables alone. Otherwise the
 * site's settings are used and `REGION`, `PATH_STYLE` and `ACL` replace the site's one by one. Everything is checked by the factory's own rules
 * (`FilesystemFactory::s3Options()`): the endpoint, key and secret together, the ACL. No message holds a value of a variable.
 */
final class FilesMoveTarget
{
    /** The variables, and the setting each is. */
    private const VARIABLES = [
        'KEY' => 'aws_key',
        'SECRET' => 'aws_secret',
        'ENDPOINT' => 'aws_endpoint',
        'REGION' => 'aws_region',
        'PATH_STYLE' => 'aws_path_style',
        'ACL' => 'aws_acl',
    ];

    /** The settings of a target that are no secret: what `config.ini` shows of it. */
    private const SHOWN = ['aws_region', 'aws_endpoint', 'aws_path_style', 'aws_acl'];

    /**
     * Holds the target's settings, where it is and whether it has a service of its own.
     *
     * @param array<string, mixed> $config the settings the target's filesystem is built from
     */
    private function __construct(
        public readonly array $config,
        public readonly FilesPlace $place,
        public readonly bool $ownService,
    )
    {
    }

    /**
     * Works out the target of a move from the `--to` place, the site's boot settings and the `IDNO_TARGET_AWS_*` variables.
     *
     * @param string                      $to          the place given to `--to`: an absolute directory or `s3://bucket/prefix/`
     * @param array<string, mixed>        $boot        the site's boot settings
     * @param array<array-key, mixed>     $environment the process environment (`getenv()`)
     *
     * @throws TechnicalException for a place or a setting that is refused; the message names settings and variables, never a value
     */
    public static function resolve(string $to, array $boot, array $environment): self
    {
        $to = trim($to);
        if ($to === '') {
            throw new TechnicalException('--to names no place: give a directory (an absolute path) or s3://bucket/prefix/.');
        }
        if (preg_match('/[\x00-\x1f\x7f"\'\\\\]/', $to) === 1) {
            throw new TechnicalException('--to has a control character, a quote or a backslash in it: it could not be written in config.ini.');
        }
        $s3 = str_starts_with($to, 's3://');
        if (!$s3 && str_contains($to, '://')) {
            throw new TechnicalException('--to is a directory (an absolute path) or s3://bucket/prefix/: other kinds of address are not supported.');
        }

        $given = [];
        foreach (self::VARIABLES as $name => $setting) {
            $value = $environment['IDNO_TARGET_AWS_' . $name] ?? false;
            if (is_string($value) && trim($value) !== '') {
                $given[$setting] = trim($value);
            }
        }

        if (!$s3) {
            if (!str_starts_with($to, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $to) !== 1) {
                throw new TechnicalException('--to is a directory given as an absolute path: a relative one would depend on where the command is run.');
            }
            if ($given !== []) {
                throw new TechnicalException('IDNO_TARGET_AWS_* variables are set but --to is a directory: they are for s3:// targets. Unset them or give an s3:// address.');
            }
            $path = rtrim($to, '/');
            if ($path === '') {
                throw new TechnicalException('--to is the root directory: give a directory of its own.');
            }
            if (file_exists($path) && !is_dir($path)) {
                throw new TechnicalException('--to names something that is not a directory.');
            }
            $config = ['uploadpath' => $path . '/'] + $boot;

            return new self($config, FilesPlace::fromConfig($config), false);
        }

        $location = substr($to, strlen('s3://'));
        $slash    = strpos($location, '/');
        $bucket   = $slash === false ? $location : substr($location, 0, $slash);
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9.\-_]{1,62}\z/', $bucket) !== 1) {
            throw new TechnicalException('--to names no valid bucket: it is s3://bucket/prefix/.');
        }
        $prefix = $slash === false ? '' : trim(substr($location, $slash), '/');
        $config = ['uploadpath' => 's3://' . $bucket . '/' . ($prefix === '' ? '' : $prefix . '/')] + $boot;

        $own = isset($given['aws_key']) || isset($given['aws_secret']) || isset($given['aws_endpoint']);
        if ($own) {
            foreach (array_values(self::VARIABLES) as $setting) {
                unset($config[$setting]);
            }
        }
        foreach ($given as $setting => $value) {
            $config[$setting] = $value;
        }
        try {
            FilesystemFactory::s3Options($config);
        } catch (TechnicalException $e) {
            throw new TechnicalException('The settings of the target are refused' . ($given !== [] ? ' (IDNO_TARGET_AWS_*)' : '') . ': ' . $e->getMessage());
        }

        return new self($config, FilesPlace::fromConfig($config), $own);
    }

    /**
     * The lines that make a site use this target, to put in `configuration/config.ini`, with no secret in them. The key and the secret are named
     * by the caller, in words, because what they are depends on where the settings came from.
     *
     * @return list<string> The `name = 'value'` lines: the upload path first, then each non-secret object storage setting that is set
     */
    public function iniLines(): array
    {
        $lines = ["uploadpath = '" . $this->config['uploadpath'] . "'"];
        if (!$this->place->isObjectStorage()) {
            return $lines;
        }
        foreach (self::SHOWN as $setting) {
            $value = $this->config[$setting] ?? '';
            $value = is_bool($value) ? ($value ? 'true' : '') : (is_scalar($value) ? (string) $value : '');
            if ($value !== '' && preg_match('/\A[A-Za-z0-9._:\/@+\-]+\z/', $value) === 1) {
                $lines[] = $setting . " = '" . $value . "'";
            }
        }

        return $lines;
    }
}
