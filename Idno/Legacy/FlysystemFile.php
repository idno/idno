<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Storage\Files\FileStore;
use Idno\Storage\Files\FileStoreException;
use Idno\Storage\Files\StoredFile;

/**
 * A stored file, as the legacy Idno\Files\File API shows it: its id, its metadata, `$file` (the
 * metadata plus `_id` and `length`) and `$internal_filename` (the absolute path of the file on a
 * local upload directory; '' on any other filesystem). The bytes are read from the FileStore as
 * streams. The legacy API never threw: a failure is logged and gives the legacy failure value.
 */
final class FlysystemFile extends \Idno\Files\File
{
    public string $internal_filename = '';

    /** When the stored bytes were last written, as a timestamp; null when the filesystem cannot say */
    public ?int $lastModified = null;

    /**
     * @param FileStore                            $store            The file store the bytes are read from and deleted in
     * @param StoredFile                           $stored           The file's record: its id, metadata, size and last write time
     * @param string                               $internalFilename The absolute path of the file on a local upload directory; '' on any other filesystem
     * @param \Closure(): \Psr\Log\LoggerInterface $logger           Gives the logger that failures to read or delete are written to
     */
    public function __construct(
        private readonly FileStore $store,
        StoredFile $stored,
        string $internalFilename,
        private readonly \Closure $logger,
    )
    {
        $this->_id               = $stored->id;
        $this->metadata          = $stored->metadata;
        $this->file              = $stored->metadata;
        $this->file['_id']       = $stored->id;
        $this->file['length']    = $stored->size;
        $this->internal_filename = $internalFilename;
        $this->lastModified      = $stored->lastModified;
    }

    /**
     * This file's contents as a string, or null when they cannot be read. The whole file is held in memory, so for a large file read
     * a stream with getResource() instead.
     *
     * @return string|null The file's bytes; null when they cannot be read
     */
    public function getBytes()
    {
        $stream = $this->getResource();
        if ($stream === false) {
            return null;
        }
        $bytes = stream_get_contents($stream);
        fclose($stream);

        return $bytes;
    }

    /**
     * The size of the file in bytes.
     *
     * @return int The size in bytes, as the store recorded it
     */
    public function getSize()
    {
        return $this->file['length'];
    }

    /**
     * Sends the contents of the file to the output, after closing any output buffers. Sends nothing when the file cannot be read.
     */
    public function passThroughBytes()
    {
        $stream = $this->getResource();
        if ($stream === false) {
            return;
        }
        \Idno\Http\Controller\File\FileStream::endOutputBuffers();
        fpassthru($stream);
        fclose($stream);
    }

    /**
     * A stream of the file's bytes, or false.
     *
     * @return resource|false A readable stream of the file's bytes, which the caller closes; false when the store cannot read the file (logged)
     */
    public function getResource()
    {
        try {
            return $this->store->readStream($this->_id);
        } catch (FileStoreException $e) {
            ($this->logger)()->error('Could not read a file', ['error' => $e]);

            return false;
        }
    }

    /**
     * A stream of the bytes from position `$from` to position `$to` (both inclusive, counted from 0), or false: on object storage one request
     * for that range.
     *
     * @param int $from The first byte to read, counted from 0
     * @param int $to   The last byte to read, counted from 0
     *
     * @return resource|false A readable stream of those bytes, which the caller closes; false when the store cannot read the range (logged)
     */
    public function getRangeResource(int $from, int $to)
    {
        try {
            return $this->store->readRange($this->_id, $from, $to);
        } catch (FileStoreException $e) {
            ($this->logger)()->error('Could not read a file', ['error' => $e]);

            return false;
        }
    }

    /**
     * Deletes the file and its metadata from the store. Returns false (and logs it) when the store refuses.
     *
     * @return bool True when the file was deleted, false when the store refused
     */
    public function delete()
    {
        try {
            $this->store->delete($this->_id);

            return true;
        } catch (FileStoreException $e) {
            ($this->logger)()->error('Could not delete a file', ['error' => $e]);

            return false;
        }
    }

    /**
     * Copies the file's bytes to the local path $path. Returns false when the file cannot be read or the path cannot be written.
     *
     * @param string $path The local path to write the bytes to
     *
     * @return bool True when all the bytes were copied, false when the file cannot be read or the path cannot be written
     */
    public function write($path)
    {
        $stream = $this->getResource();
        if ($stream === false) {
            return false;
        }
        $target = @fopen((string) $path, 'wb');
        if ($target === false) {
            fclose($stream);

            return false;
        }
        $copied = stream_copy_to_stream($stream, $target);
        fclose($stream);

        return fclose($target) && $copied !== false;
    }

    /**
     * The file's filename: the one in its metadata, else the name of its stored file.
     *
     * @return string The file's name
     */
    public function getFilename()
    {
        if (!empty($this->metadata['filename'])) {
            return $this->metadata['filename'];
        }

        return basename($this->store->path($this->_id));
    }
}
