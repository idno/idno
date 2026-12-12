<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;

/**
 * Which folder of the upload directory is the site's: the one that actually holds its files.
 *
 * A site's files are in a folder named after the host it was served at. When that name is not given (the setting `file_path_host`), it is found from
 * what is there, in this order: the first candidate (the host of the site's address, then the hosts it had before) whose folder HOLDS FILES; else the
 * one folder of the upload directory that holds files, whatever it is called (a site whose web server named it differently: a proxy's upstream name, a
 * port, capitals); else none (a site with no files yet, or several unknown folders, which are never guessed between: `others` names them).
 *
 * Only reads, and answers the same for the same files. A lookup that fails throws a `FileStoreException`: it decides nothing. The cost is one listing
 * of the upload directory and, for each folder looked into, a listing that stops at its first file (on S3 each is a request), which a caller pays
 * until it has stored the answer.
 */
final class FilesFolderChoice
{
    public const HELD = 'held';

    public const ADOPTED = 'adopted';

    public const AMBIGUOUS = 'ambiguous';

    public const NONE = 'none';

    /** a lookup that failed (only `FilesFolderSettler` answers it) */
    public const FAILED = 'failed';

    public function __construct(private readonly FilesystemOperator $filesystem)
    {
    }

    /**
     * @param list<string> $candidates folder names, the best first
     *
     * @throws FileStoreException when the upload directory cannot be read
     */
    public function choose(array $candidates): FilesFolderResult
    {
        try {
            $folders = [];
            foreach ($this->filesystem->listContents('', false) as $item) {
                if ($item instanceof DirectoryAttributes && !str_starts_with(basename($item->path()), '.')) {
                    $folders[] = basename($item->path());
                }
            }
            $holding = [];
            foreach ($folders as $folder) {
                $holding[$folder] = null;
            }
            $holds = function (string $folder) use (&$holding): bool {
                return $holding[$folder] ??= $this->holdsFiles($folder);
            };

            foreach ($candidates as $candidate) {
                if (in_array($candidate, $folders, true) && $holds($candidate)) {
                    return new FilesFolderResult($candidate, self::HELD, []);
                }
            }
            $withFiles = array_values(array_filter($folders, $holds));
        } catch (FilesystemException $e) {
            throw new FileStoreException('The upload directory could not be read to find the folder of the site\'s files.', 0, $e);
        }
        sort($withFiles);

        return match (count($withFiles)) {
            0 => new FilesFolderResult(null, self::NONE, []),
            1 => new FilesFolderResult($withFiles[0], self::ADOPTED, []),
            default => new FilesFolderResult(null, self::AMBIGUOUS, $withFiles),
        };
    }

    /**
     * @throws FilesystemException
     */
    private function holdsFiles(string $folder): bool
    {
        foreach ($this->filesystem->listContents($folder, true) as $item) {
            if ($item->isFile()) {
                return true;
            }
        }

        return false;
    }
}
