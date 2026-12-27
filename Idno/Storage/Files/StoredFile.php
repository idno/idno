<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

/**
 * A stored file's identity, metadata, size and the time its bytes were last written (null when the filesystem cannot say). The bytes are read from the store as a stream.
 */
final class StoredFile
{
    /**
     * Holds what the file store knows of a file.
     *
     * @param array<string, mixed> $metadata What the store recorded about the file (its name, type and other properties), by key.
     */
    public function __construct(
        public readonly string $id,
        public readonly array $metadata,
        public readonly int $size,
        public readonly ?int $lastModified = null,
    )
    {
    }
}
