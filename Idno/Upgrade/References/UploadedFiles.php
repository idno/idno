<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Config\BootConfig;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use Idno\Storage\SettingsRecordStore;

/**
 * Where the site's uploaded files are, for the upgrade, which runs without the legacy application and so cannot ask the site's configuration.
 *
 * The uploads are under the upload directory (`uploadpath` of the boot configuration), in a folder named after the site: `file_path_host`, else the host of the
 * site's `url` with `www.` taken out. The folder is chosen, in this order, from the boot configuration's `file_path_host`, the stored `file_path_host`, the
 * host of the boot configuration's `url`, the host of the stored `url`: the first that is set. A name that is not a plain directory name is no folder
 * (nothing is guessed).
 *
 * A plain helper of the upgrade, built by the container.
 */
final class UploadedFiles
{
    public function __construct(private readonly BootConfig $boot)
    {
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
        return new FileStore(FilesystemFactory::fromConfig($this->boot->all()), $directory);
    }

    private static function stored(Connection $db, string $name): mixed
    {
        $value = $db->fetchOne('select `value` from `' . SettingsRecordStore::TABLE . '` where `name` = ?', [$name]);

        return is_string($value) ? json_decode($value, true) : null;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function hostOf(mixed $url): ?string
    {
        $host = is_string($url) ? parse_url($url, PHP_URL_HOST) : null;

        // As Idno\Core\Config::pathHost() makes it
        return is_string($host) && $host !== '' ? str_replace('www.', '', $host) : null;
    }

    private static function isDirectoryName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9._-]{1,255}\z/', $name) === 1 && $name !== '.' && $name !== '..';
    }
}
