<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;

/**
 * What a file store reads from a filesystem that is object storage, in the one request each takes there: Flysystem asks one request for a file's size and
 * another for its date, and has no read that starts at a position. A filesystem that does not implement this is read by Flysystem's own calls
 * (on a local directory a stat and a seek cost nothing).
 */
interface ObjectReader
{
    /**
     * The size and modification time of a file, from one request. Null when there is no such file.
     *
     * @throws FilesystemException when the answer cannot be had (the service is down, the credentials are refused)
     */
    public function stat(string $path): ?FileAttributes;

    /**
     * A small file's contents, from one request. Null when there is no such file (a missing file is told by that request, with no second one to confirm it).
     *
     * @throws FilesystemException when the answer cannot be had
     */
    public function readIfExists(string $path): ?string;

    /**
     * The bytes of a file from position `$from` to position `$to` (both inclusive; null: to the end), asked of the service as a range, so that
     * nothing before `$from` and nothing after `$to` is sent.
     *
     * @param string $path The file's path in the store
     * @param int $from The first byte to send, counting from 0
     * @param int|null $to The last byte to send; null means to the end of the file
     *
     * @return resource A readable stream of just those bytes
     *
     * @throws FilesystemException when the file is not there or cannot be read
     */
    public function readRange(string $path, int $from, ?int $to);
}
