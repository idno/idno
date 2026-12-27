<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use League\Flysystem\DirectoryListing;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;

/**
 * A filesystem that writes down what is done to it and lets a test interfere: change the bytes that are written, change what a read gives,
 * fail a write or a listing, or do something to the store while a file is being read. The adapter underneath is a real one (a local directory).
 */
final class TamperedFilesystem extends Filesystem
{
    /** @var list<string> the paths written, in order */
    public array $writes = [];

    /** @var list<string> the paths deleted, in order */
    public array $deletes = [];

    /** @var array<string, int> how many times each path was opened for reading */
    public array $reads = [];

    /**
     * Wraps a real adapter, with the hooks a test wants (any may be left out).
     *
     * @param FilesystemAdapter $adapter the real adapter underneath
     * @param \Closure(string, resource): (resource|null)|null            $onWrite called with the path and the stream about to be written: it may throw, or return the stream to write instead
     * @param \Closure(string, int, self): (resource|null)|null           $onRead  called with the path, the number of this read and the filesystem: it may do things to the store, throw, or return a stream to read instead
     * @param \Closure(): void|null                                       $onList  called when a listing is asked for: it may throw
     * @param \Closure(string): void|null                                $onDelete called with the path about to be deleted: it may throw
     * @param \Closure(list<\League\Flysystem\StorageAttributes>): list<\League\Flysystem\StorageAttributes>|null $order a listing is made whole first and put in the order this gives (a directory's entries come in any order)
     */
    public function __construct(
        FilesystemAdapter $adapter,
        public ?\Closure $onWrite = null,
        public ?\Closure $onRead = null,
        public ?\Closure $onList = null,
        public ?\Closure $onDelete = null,
        public ?\Closure $order = null,
    )
    {
        parent::__construct($adapter);
    }

    /** Notes the path, then writes. */
    public function write(string $location, string $contents, array $config = []): void
    {
        $this->writes[] = $location;
        parent::write($location, $contents, $config);
    }

    /**
     * Notes the path, lets `onWrite` throw or replace the stream, then writes.
     *
     * @param resource $contents the stream to write
     */
    public function writeStream(string $location, $contents, array $config = []): void
    {
        $this->writes[] = $location;
        if ($this->onWrite !== null) {
            $contents = ($this->onWrite)($location, $contents) ?? $contents;
        }
        parent::writeStream($location, $contents, $config);
    }

    /**
     * Counts the read of the path, lets `onRead` act or give another stream, then reads.
     *
     * @return resource the stream `onRead` gave, or the file's own
     */
    public function readStream(string $location)
    {
        $this->reads[$location] = ($this->reads[$location] ?? 0) + 1;
        if ($this->onRead !== null) {
            $replacement = ($this->onRead)($location, $this->reads[$location], $this);
            if (is_resource($replacement)) {
                return $replacement;
            }
        }

        return parent::readStream($location);
    }

    /** Lets `onDelete` act (it may throw), notes the path, then deletes. */
    public function delete(string $location): void
    {
        if ($this->onDelete !== null) {
            ($this->onDelete)($location);
        }
        $this->deletes[] = $location;
        parent::delete($location);
    }

    /** Lets `onList` act (it may throw), then lists, in the order `order` gives when it is set. */
    public function listContents(string $location, bool $deep = self::LIST_SHALLOW): DirectoryListing
    {
        if ($this->onList !== null) {
            ($this->onList)();
        }

        if ($this->order !== null) {
            return new DirectoryListing(($this->order)(parent::listContents($location, $deep)->toArray()));
        }

        return parent::listContents($location, $deep);
    }

    /**
     * A stream over these bytes.
     *
     * @return resource the stream, rewound to its start
     */
    public static function stream(string $bytes)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
