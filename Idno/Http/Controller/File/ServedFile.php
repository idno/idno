<?php

declare(strict_types=1);

namespace Idno\Http\Controller\File;

/**
 * A stored file a viewer may be sent: what the page needs to answer for it (its size, type and last change, which caching it is given) and how to read it.
 * A value object: not a service.
 */
final class ServedFile
{
    /**
     * Describes the file and holds the ways to read it.
     *
     * @param int                 $size        The size in bytes
     * @param string              $mimeType    The stored type, with any line break cut
     * @param int|null            $lastChange  When it last changed, as a timestamp; null when that is unknown (the page then sends no date and answers no conditional request)
     * @param \Closure(): mixed   $open        A stream of its bytes, or false when it cannot be read
     * @param \Closure(int, int): mixed $openRange A stream of the bytes from one position to another (counted from 0, both inclusive), the first of them first, or false when they cannot be read:
     *                                           the store is asked for those bytes only, never for the file
     * @param (\Closure(): mixed)|null $passThrough Writes the whole file to the output (ending the output buffers first), or null when the file cannot
     */
    public function __construct(
        public readonly int $size,
        public readonly string $mimeType,
        public readonly ?int $lastChange,
        public readonly FileCaching $caching,
        private readonly \Closure $open,
        private readonly \Closure $openRange,
        private readonly ?\Closure $passThrough,
    )
    {
    }

    /**
     * A stream of the file's bytes, or false.
     *
     * @return resource|false A readable stream of all the bytes, or false when the file cannot be read
     */
    public function open(): mixed
    {
        return ($this->open)();
    }

    /**
     * A stream of the bytes from position `$from` to position `$to`, both inclusive, the first of them first (a reader takes `$to - $from + 1` bytes), or false.
     *
     * @param int $from The position of the first byte wanted, counted from 0
     * @param int $to   The position of the last byte wanted
     * @return resource|false A readable stream of those bytes, or false when they cannot be read
     */
    public function openRange(int $from, int $to): mixed
    {
        return ($this->openRange)($from, $to);
    }

    /**
     * Write the whole file to the output. False, and nothing written, when the file cannot do it itself.
     */
    public function passThrough(): bool
    {
        if ($this->passThrough === null) {
            return false;
        }
        ($this->passThrough)();

        return true;
    }
}
