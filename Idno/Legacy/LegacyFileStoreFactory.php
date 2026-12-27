<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use League\Flysystem\FilesystemOperator;

/**
 * Builds the container's Flysystem filesystem and FileStore when they are first fetched.
 *
 * The filesystem is the one `FilesystemFactory` makes from the boot configuration: a local directory, or S3 for an `s3://` upload path. It throws a
 * `\LogicException` when there is no upload path. The store keeps files under the site's base directory, `Config::getFileBaseDirName()`, which is
 * asked again at each call because it can change with the `file_path_host` setting and the `file/path/host` event. Before a file is written the
 * folder is settled and kept (`Config::settleFilesFolderForWrite()`). The store therefore needs the legacy application, like the storage
 * services: do not fetch it before the application has booted.
 */
final class LegacyFileStoreFactory
{
    /**
     * @param BootConfig $bootConfig The boot configuration, which holds the upload path
     */
    public function __construct(private readonly BootConfig $bootConfig)
    {
    }

    /**
     * The Flysystem filesystem for the configured upload path.
     */
    public function filesystem(): FilesystemOperator
    {
        return FilesystemFactory::fromConfig($this->bootConfig->all());
    }

    /**
     * A FileStore that keeps files on the given filesystem under the site's files folder.
     */
    public function store(FilesystemOperator $filesystem): FileStore
    {
        return new FileStore(
            $filesystem,
            static fn (): string => (string) Idno::site()->config()->getFileBaseDirName(),
            static fn () => Idno::site()->config()->settleFilesFolderForWrite(),
            static fn () => Idno::site()->logging(),
        );
    }
}
