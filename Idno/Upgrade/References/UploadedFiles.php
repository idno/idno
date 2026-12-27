<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use AsyncAws\S3\S3Client;
use Doctrine\DBAL\Connection;
use Idno\Config\BootConfig;
use Idno\Storage\Files\FilesCheck;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use Idno\Storage\SettingsRecordStore;

/**
 * Where the site's uploaded files are, for the upgrade, which runs without the legacy application and so cannot ask the site's configuration.
 *
 * The uploads are under the upload directory (`uploadpath` of the boot configuration: a directory, or object storage), in a folder named after the site: `file_path_host`, else the host of the
 * site's `url` with `www.` taken out. The folder is chosen, in this order, from the boot configuration's `file_path_host`, the stored `file_path_host`, the
 * host of the boot configuration's `url`, the host of the stored `url`: the first that is set. A name that is not a plain directory name is no folder
 * (nothing is guessed).
 *
 * A plain helper of the upgrade, built by the container.
 */
final class UploadedFiles
{
    private ?FilesCheck $checked = null;

    /**
     * Takes the boot configuration and, for tests, a replacement object storage client.
     *
     * @param S3Client|null $s3 replaces the client built from the boot configuration (tests pass one on a fake service)
     */
    public function __construct(private readonly BootConfig $boot, private readonly ?S3Client $s3 = null)
    {
    }

    /**
     * Whether the upload directory is object storage (`uploadpath = s3://bucket/prefix/`): the files are read and marked where they are, in the bucket, and
     * nothing is copied. The storage settings (`aws_*`, including the old `IDNO_AWS_S3_*` and `CLOUDCUBE_*` variables) are the boot configuration's.
     */
    public function isObjectStorage(): bool
    {
        return FilesystemFactory::isS3($this->boot->all());
    }

    /**
     * Whether the object storage cannot be used (a setting wrong, the service not reachable, the key refused, no such bucket: `FilesCheck`); null when it can,
     * and for a directory. Asked once for each helper, with a real write, read and delete of one small object: a site whose files are in a bucket that
     * cannot be used would otherwise be told its files were not found.
     */
    public function problem(): ?FilesCheck
    {
        if (!$this->isObjectStorage()) {
            return null;
        }
        $this->checked ??= FilesCheck::of($this->boot->all(), $this->s3);

        return $this->checked->ok() ? null : $this->checked;
    }

    /**
     * Whether the boot configuration holds the key and secret of the storage (`aws_key` and `aws_secret`: they are read from there only).
     */
    public function suppliesCredentials(): bool
    {
        return self::text($this->boot->get('aws_key')) !== null && self::text($this->boot->get('aws_secret')) !== null;
    }

    /**
     * Whether the site has an upload directory.
     */
    public function configured(): bool
    {
        $path = $this->boot->get('uploadpath');

        return is_string($path) && trim($path, ' /') !== '';
    }

    /**
     * The folder's name, or null when none can be named (nothing is set, or what is set is not a directory name).
     */
    public function directory(Connection $db): ?string
    {
        foreach ([
            self::text($this->boot->get('file_path_host')),
            self::text(self::stored($db, 'file_path_host')),
            self::hostOf($this->boot->get('url')),
            self::hostOf(self::stored($db, 'url')),
        ] as $candidate) {
            if ($candidate !== null && $candidate !== '') {
                return self::isDirectoryName($candidate) ? $candidate : null;
            }
        }

        return null;
    }

    /**
     * Whether the boot configuration or the stored settings already name the folder (`file_path_host`).
     */
    public function isNamed(Connection $db): bool
    {
        return self::text($this->boot->get('file_path_host')) !== null || self::text(self::stored($db, 'file_path_host')) !== null;
    }

    /**
     * Whether the boot configuration names the folder: then no setting is stored for it.
     */
    public function isPinned(): bool
    {
        return self::text($this->boot->get('file_path_host')) !== null;
    }

    /**
     * The files of the folder.
     */
    public function store(string $directory): FileStore
    {
        return new FileStore(FilesystemFactory::fromConfig($this->boot->all(), $this->s3), $directory);
    }

    /** The decoded value of the named setting in the settings table; null when there is none. */
    private static function stored(Connection $db, string $name): mixed
    {
        $value = $db->fetchOne('select `value` from `' . SettingsRecordStore::TABLE . '` where `name` = ?', [$name]);

        return is_string($value) ? json_decode($value, true) : null;
    }

    /** The text when it is a string with something other than white space in it, otherwise null. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** The host of the address without a leading `www.`; null when it is not an address with a host. */
    private static function hostOf(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        // As Idno\Core\Config::pathHost() makes it
        return is_string($host) && $host !== '' ? str_replace('www.', '', $host) : null;
    }

    /** Whether the name is a plain directory name: letters, digits, dot, underscore and hyphen, and not `.` or `..`. */
    private static function isDirectoryName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9._-]{1,255}\z/', $name) === 1 && $name !== '.' && $name !== '..';
    }
}
