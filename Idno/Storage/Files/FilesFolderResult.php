<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

/**
 * What `FilesFolderChoice` found: the folder (null for none), how (`FilesFolderChoice::HELD`, `ADOPTED`, `AMBIGUOUS` or `NONE`) and, when ambiguous, the folders that hold files.
 */
final class FilesFolderResult
{
    /**
     * Holds what the lookup found.
     *
     * @param string|null $folder the folder chosen for the site's files, or null when none was chosen
     * @param string $kind how it was found: one of the `FilesFolderChoice` constants
     * @param list<string> $others other folders that hold files besides the chosen one, or the competing folders when the answer is ambiguous; empty when there are none
     */
    public function __construct(
        public readonly ?string $folder,
        public readonly string $kind,
        public readonly array $others,
    )
    {
    }
}
