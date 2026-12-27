<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;

/**
 * Which folder of the upload directory is the site's, when no setting says. A folder is the site's when the site declares it (the host of
 * its address, or of an address it had before: the CANDIDATES) or when it can be shown to hold one of the site's own files (the ids of
 * files that its posts attach, the PROOFS). A folder that is neither is never taken: another site may share the upload directory.
 *
 *  1. When the site has been served at other addresses (`$searchCandidates`), the first candidate whose folder holds files. When more than
 *     one does, the first is used and the others are named (`others`: a split site).
 *  2. With no proofs (the site's posts attach no file the lookup can see) there is nothing to find: no folder (`NONE`). The directory is not
 *     listed.
 *  3. The first candidate when one of the proofs is found in it (`HELD`), whatever else the directory holds. When every proof is found there,
 *     nothing more is looked at; when some are not, the upload directory is listed and the folders that hold those are named (`others`: a
 *     split site), unless it has more than `MOST_FOLDERS` folders or cannot be listed: then none are named.
 *  4. Else the one folder of the upload directory (it is listed once) in which a proof is found (`ADOPTED`). Several: none is taken
 *     (`AMBIGUOUS`, `others` names them). None: `NONE`. At most `MOST_FOLDERS` folders that are not candidates are looked into: a directory
 *     with more is `AMBIGUOUS` (at most `MOST_FOLDERS` times the number of proofs file checks).
 *
 * Only reads. A lookup that fails throws a `FileStoreException`: it decides nothing. A listing of the upload directory is one list request
 * on S3, a check of a folder one more, and a check of a file one request.
 */
final class FilesFolderChoice
{
    public const HELD = 'held';

    public const ADOPTED = 'adopted';

    public const AMBIGUOUS = 'ambiguous';

    public const NONE = 'none';

    /** the most unknown folders looked into for the site's files; a directory with more is not told apart (`AMBIGUOUS`) */
    public const MOST_FOLDERS = 20;

    /** a lookup that failed (only `FilesFolderSettler` answers it) */
    public const FAILED = 'failed';

    /**
     * Takes the file store whose folders are looked into.
     */
    public function __construct(private readonly FilesystemOperator $filesystem)
    {
    }

    /**
     * Decides which folder of the upload directory holds the site's files: a candidate that holds files, else the one other folder that holds files the
     * site's records attach. The result says which it is (`HELD`, `ADOPTED`), or that it is not clear (`AMBIGUOUS`) or nothing was found (`NONE`).
     *
     * @param list<string>                 $candidates       folder names, the best first: the address's own host, then the hosts of its previous addresses
     * @param bool                         $searchCandidates whether the candidates are looked into for files (the site has had other addresses)
     * @param \Closure(): list<string>     $proofs           asked only when needed: ids of files the site's records attach
     *
     * @throws FileStoreException when the storage cannot be read
     */
    public function choose(array $candidates, bool $searchCandidates, \Closure $proofs): FilesFolderResult
    {
        try {
            if ($searchCandidates) {
                $holding = array_values(array_filter($candidates, fn (string $folder): bool => $this->holdsFiles($folder)));
                if ($holding !== []) {
                    return new FilesFolderResult($holding[0], self::HELD, array_slice($holding, 1));
                }
            }

            $ids = $proofs();
            if ($ids === []) {
                return new FilesFolderResult(null, self::NONE, []);
            }
            $searched = $ids;
            $own      = $candidates !== [] && $this->hasAny($candidates[0], $ids);
            if ($own) {
                $searched = array_values(array_filter($ids, fn (string $id): bool => !$this->hasAny($candidates[0], [$id])));
                if ($searched === []) {
                    return new FilesFolderResult($candidates[0], self::HELD, []);
                }
                // the address's own folder is proven the site's, whatever else is in the directory: looking for a split is best effort (it
                // is skipped for a directory with many folders, and a failure of it changes nothing)
                try {
                    $others = $this->provedFolders($candidates, $searched);
                } catch (FilesystemException) {
                    $others = [];
                }

                return new FilesFolderResult($candidates[0], self::HELD, $others);
            }

            $unknown = $this->unknownFolders($candidates);
            if (count($unknown) > self::MOST_FOLDERS) {
                return new FilesFolderResult(null, self::AMBIGUOUS, $unknown);
            }
            $proved = array_values(array_filter($unknown, fn (string $folder): bool => $this->hasAny($folder, $searched)));
        } catch (FilesystemException $e) {
            throw new FileStoreException('The upload directory could not be read to find the folder of the site\'s files.', 0, $e);
        }
        sort($proved);

        return match (count($proved)) {
            0 => new FilesFolderResult(null, self::NONE, []),
            1 => new FilesFolderResult($proved[0], self::ADOPTED, []),
            default => new FilesFolderResult(null, self::AMBIGUOUS, $proved),
        };
    }

    /**
     * The folders that are not candidates, sorted, and at most one more than the bound (a directory with more is not read to its end).
     *
     * @param list<string> $candidates The folder names that are already known, and so left out
     *
     * @return list<string> The names of the other folders (those starting with a dot left out), sorted
     * @throws FilesystemException
     */
    private function unknownFolders(array $candidates): array
    {
        $unknown = [];
        foreach ($this->filesystem->listContents('', false) as $item) {
            $name = basename($item->path());
            if ($item instanceof DirectoryAttributes && !str_starts_with($name, '.') && !in_array($name, $candidates, true)) {
                $unknown[] = $name;
                if (count($unknown) > self::MOST_FOLDERS) {
                    break;
                }
            }
        }
        sort($unknown);

        return $unknown;
    }

    /**
     * The folders, other than the candidates, that hold one of the files: none for a directory with more than the bound.
     *
     * @param list<string> $candidates The folder names that are already known, and so left out
     * @param list<string> $ids        The ids of files the site's records attach
     *
     * @return list<string> The names of the folders that hold at least one of the files, sorted; empty when there are none or too many folders to look into
     * @throws FilesystemException
     */
    private function provedFolders(array $candidates, array $ids): array
    {
        $unknown = $this->unknownFolders($candidates);
        if (count($unknown) > self::MOST_FOLDERS) {
            return [];
        }

        return array_values(array_filter($unknown, fn (string $folder): bool => $this->hasAny($folder, $ids)));
    }

    /**
     * Whether the folder holds a file at any depth.
     *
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

    /**
     * Whether the folder holds a file with at least one of these ids.
     *
     * @param list<string> $ids The ids of files to look for
     *
     * @throws FilesystemException
     */
    private function hasAny(string $folder, array $ids): bool
    {
        foreach ($ids as $id) {
            $path = FileStore::pathIn($folder, $id);
            if ($path !== null && $this->filesystem->fileExists($path)) {
                return true;
            }
        }

        return false;
    }
}
