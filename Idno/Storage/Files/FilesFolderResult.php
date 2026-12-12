<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

/**
 * What `FilesFolderChoice` found: the folder (null for none), how (`FilesFolderChoice::HELD`, `ADOPTED`, `AMBIGUOUS` or `NONE`) and, when ambiguous, the folders that hold files.
 */
final class FilesFolderResult
{
    /**
     * @param list<string> $others
     */
    public function __construct(
        public readonly ?string $folder,
        public readonly string $kind,
        public readonly array $others,
    )
    {
    }
}
