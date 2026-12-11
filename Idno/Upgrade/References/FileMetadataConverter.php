<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Idno\Storage\Files\FileStore;

/**
 * Marks a stored file with the record it belongs to, as the file's metadata (the `.data` beside the bytes) holds it: `attached_entity_id`, the record's id.
 * The file endpoint reads that key to ask the record who may have the file; a file marked by no key at all is served to everyone.
 *
 * Only through FileStore::updateMetadata(), which merges the key into what the file holds and writes nothing when nothing changes. `attached_entity` (the public
 * id an earlier release recorded) is never touched: it is what an install that goes back to the earlier release reads. A file that already names another
 * record is left as it is (the first record that claimed it keeps it), and a file that is not in the folder is counted and left.
 */
final class FileMetadataConverter
{
    /** The file now names the record: its metadata was written. */
    public const WRITTEN = 'written';

    /** The file already named the record: nothing was written. */
    public const UNCHANGED = 'unchanged';

    /** There is no such file in the folder. */
    public const MISSING = 'missing';

    /** The file names another record already: nothing was written. */
    public const CLAIMED = 'claimed';

    public function __construct(private readonly FileStore $files)
    {
    }

    /**
     * What happened to the file: one of the constants.
     */
    public function outcome(string $fileId, string $entityId): string
    {
        $file = $this->files->find($fileId);
        if ($file === null) {
            return self::MISSING;
        }
        $named = $file->metadata['attached_entity_id'] ?? null;
        if (is_string($named) && $named !== '') {
            return $named === $entityId ? self::UNCHANGED : self::CLAIMED;
        }

        return $this->files->updateMetadata($fileId, ['attached_entity_id' => $entityId]) ? self::WRITTEN : self::MISSING;
    }

    /**
     * Whether the file names the record when this returns (written now or before).
     */
    public function attach(string $fileId, string $entityId): bool
    {
        return in_array($this->outcome($fileId, $entityId), [self::WRITTEN, self::UNCHANGED], true);
    }

    /**
     * Whether the file is in the folder.
     */
    public function has(string $fileId): bool
    {
        return $this->files->has($fileId);
    }
}
