<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;

/**
 * Uploaded files on a Flysystem filesystem, in the layout every Idno site has used:
 * `<directory>/<id[0]>/<id[1]>/<id[2]>/<id[3]>/<id>.file` holds the bytes and the `.data` file beside
 * it holds the metadata as `json_encode($metadata)`. A file exists when both are there: the metadata says who may read the bytes, so bytes
 * with no readable metadata (a store that stopped between its two writes, a `.data` that was cut off) are no file, and metadata with no
 * bytes is none either. Neither half is ever served. A file is written bytes first and metadata last, so that it appears when its metadata
 * does, and a failed write removes what it wrote.
 *
 * On object storage (a filesystem that is an ObjectReader) finding a file takes two requests (the metadata, then the size and date of the
 * bytes), reading it one more, and reading a range of it one request for that range.
 *
 * An id is 32 hex digits (a local file) or 24 (a GridFS file). It is checked before any path is built
 * from it: anything else is no file, never a path.
 */
final class FileStore
{
    /** How much of a stream that cannot seek is held in memory while it is copied to a temporary file */
    private const SPOOL_MEMORY = 2097152;

    private const ID_PATTERN = '/^[a-f0-9]{24}(?:[a-f0-9]{8})?\z/i';

    private readonly \Closure|string $directory;

    /** @var array<string, true> the ids whose unreadable metadata has been logged: once each */
    private array $loggedBroken = [];

    /**
     * Takes the filesystem the files live on, where in it they go, and two optional hooks.
     *
     * @param \Closure|string  $directory   the base directory name, or a closure that returns it (asked at each call)
     * @param \Closure|null    $beforeWrite called before a new file is written, to settle the directory a first file would make (it throws a
     *                                      FileStoreException to refuse the write)
     * @param \Closure|null    $logger      returns the logger, asked only when something is logged (the site's logger needs the legacy application)
     */
    public function __construct(
        private readonly FilesystemOperator $filesystem,
        \Closure|string $directory,
        private readonly ?\Closure $beforeWrite = null,
        private readonly ?\Closure $logger = null,
    )
    {
        $this->directory = $directory;
    }

    /**
     * Store a stream under a new id and return the id.
     *
     * @param resource             $stream   The file's bytes, read from the stream's current position to its end
     * @param array<string, mixed> $metadata What is kept about the file (name, type and so on), stored as JSON beside it
     * @throws FileStoreException
     */
    public function store($stream, array $metadata): string
    {
        $id = bin2hex(random_bytes(16));
        $this->storeAs($id, $stream, $metadata);

        return $id;
    }

    /**
     * Store a stream under an id, replacing any file there.
     *
     * @param resource             $stream   The file's bytes, read from the stream's current position to its end
     * @param array<string, mixed> $metadata What is kept about the file (name, type and so on), stored as JSON beside it
     * @throws \InvalidArgumentException for an invalid id
     * @throws FileStoreException
     */
    public function storeAs(string $id, $stream, array $metadata): void
    {
        $this->beforeWrite?->__invoke();
        $path = $this->path($id);
        try {
            $json = json_encode($metadata, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new FileStoreException('The file metadata cannot be encoded as JSON.', 0, $e);
        }

        // The bytes first and the metadata last: the file is there when its metadata is, and until then a reader finds nothing. On object storage a
        // stream that cannot seek is spooled to a temporary file first: the service's client reads a body twice (to sign it, then to send it) and
        // seeks back. A stream from a wrapper written in PHP says it can seek until a seek is tried, so it is tried. A local write needs no copy.
        $spool = null;
        if ($this->filesystem instanceof ObjectReader && !self::canSeek($stream)) {
            $spool = fopen('php://temp/maxmemory:' . self::SPOOL_MEMORY, 'w+b');
            if ($spool === false || stream_copy_to_stream($stream, $spool) === false || !rewind($spool)) {
                throw new FileStoreException('The file could not be stored.');
            }
            $stream = $spool;
        }
        try {
            $this->filesystem->writeStream($path, $stream);
            $this->filesystem->write($this->dataPath($path), $json);
        } catch (FilesystemException $e) {
            // A failed store leaves nothing of the id: no bytes without metadata, and no earlier file's metadata over new bytes.
            foreach ([$path, $this->dataPath($path)] as $leftover) {
                try {
                    $this->filesystem->delete($leftover);
                } catch (FilesystemException) {
                }
            }

            throw new FileStoreException('The file could not be stored.', 0, $e);
        } finally {
            if (is_resource($spool)) {
                fclose($spool);
            }
        }
    }

    /**
     * The file with this id: its metadata, size and date. Null when there is none, or when it has no metadata that can be read (see the class).
     *
     * @throws FileStoreException
     */
    public function find(string $id): ?StoredFile
    {
        if (!self::isValidId($id)) {
            return null;
        }
        $path = $this->path($id);
        try {
            $metadata = $this->readMetadata($path, $id);
            if ($metadata === null) {
                return null;
            }
            $attributes = $this->stat($path);
        } catch (FilesystemException $e) {
            throw new FileStoreException('The file could not be read.', 0, $e);
        }
        if ($attributes === null) {
            return null;
        }

        // A file's bytes never change under its id, so its own modification time dates it; a filesystem that cannot say leaves it unknown
        return new StoredFile($id, $metadata, (int) $attributes->fileSize(), $attributes->lastModified());
    }

    /**
     * The file's bytes, from the first. Who may have them is find()'s to say: this reads them whoever asks.
     *
     * @return resource A readable stream positioned at the first byte of the file
     * @throws FileStoreException when the id is invalid, the file is not there or it cannot be read
     */
    public function readStream(string $id)
    {
        if (!self::isValidId($id)) {
            throw new FileStoreException('There is no such file.');
        }
        try {
            return $this->filesystem->readStream($this->path($id));
        } catch (FilesystemException $e) {
            throw new FileStoreException('The file could not be read.', 0, $e);
        }
    }

    /**
     * Some of the file's bytes: a stream whose first byte is the one at position `$from` and whose last is the one at position `$to` (both counted
     * from 0 and inclusive; null: the last byte of the file), so a reader takes `$to - $from + 1` bytes from it (fewer at the end of the file).
     * On object storage it is one request for that range, which sends no other byte; on a local directory the stream is positioned, which
     * reads nothing before it. The positions are the caller's to keep inside the file (the page has checked them against its size).
     *
     * @return resource A readable stream positioned at byte `$from` of the file
     * @throws FileStoreException when the id is invalid, the file is not there or it cannot be read
     */
    public function readRange(string $id, int $from, ?int $to)
    {
        if (!self::isValidId($id) || $from < 0 || ($to !== null && $to < $from)) {
            throw new FileStoreException('There is no such file.');
        }
        $path = $this->path($id);
        try {
            if ($this->filesystem instanceof ObjectReader) {
                return $this->filesystem->readRange($path, $from, $to);
            }
            $stream = $this->filesystem->readStream($path);
        } catch (FilesystemException $e) {
            throw new FileStoreException('The file could not be read.', 0, $e);
        }
        if ($from > 0 && @fseek($stream, $from) !== 0) {
            // A stream that cannot seek is read up to the position and the bytes dropped, a piece at a time
            $skipped = (int) ftell($stream);
            while ($skipped < $from && !feof($stream)) {
                $piece = fread($stream, min(8192, $from - $skipped));
                if ($piece === false || $piece === '') {
                    break;
                }
                $skipped += strlen($piece);
            }
        }

        return $stream;
    }

    /**
     * Merge metadata into the file's own. False when the file is not there; true when nothing changed (nothing is written).
     *
     * @param array<string, mixed> $metadata The keys to set; each replaces the file's value for that key, and keys not named are kept
     * @throws FileStoreException
     */
    public function updateMetadata(string $id, array $metadata): bool
    {
        if (!self::isValidId($id)) {
            return false;
        }
        $path = $this->path($id);
        try {
            $existing = $this->readMetadata($path);
            if ($existing === null || !$this->filesystem->fileExists($path)) {
                return false;
            }
            $merged   = array_merge($existing, $metadata);
            if ($merged == $existing) {
                return true;
            }
            $this->filesystem->write($this->dataPath($path), json_encode($merged, JSON_THROW_ON_ERROR));
        } catch (\JsonException | FilesystemException $e) {
            throw new FileStoreException('The file metadata could not be saved.', 0, $e);
        }

        return true;
    }

    /**
     * Replace the file's metadata altogether (updateMetadata() only merges). False when the file is not there; nothing is written when it already is as given.
     *
     * @param array<string, mixed> $metadata The file's whole new metadata; keys it does not name are dropped
     * @throws FileStoreException
     */
    public function replaceMetadata(string $id, array $metadata): bool
    {
        if (!self::isValidId($id)) {
            return false;
        }
        $path = $this->path($id);
        try {
            $existing = $this->readMetadata($path);
            if ($existing === null || !$this->filesystem->fileExists($path)) {
                return false;
            }
            if ($existing === $metadata) {
                return true;
            }
            $this->filesystem->write($this->dataPath($path), json_encode($metadata, JSON_THROW_ON_ERROR));
        } catch (\JsonException | FilesystemException $e) {
            throw new FileStoreException('The file metadata could not be saved.', 0, $e);
        }

        return true;
    }

    /**
     * Remove the file and its metadata. An invalid id or a missing file is not an error.
     *
     * @throws FileStoreException
     */
    public function delete(string $id): void
    {
        if (!self::isValidId($id)) {
            return;
        }
        $path = $this->path($id);
        try {
            $this->filesystem->delete($path);
            $this->filesystem->delete($this->dataPath($path));
        } catch (FilesystemException $e) {
            throw new FileStoreException('The file could not be deleted.', 0, $e);
        }
    }

    /**
     * Whether there is a file with this id: bytes and readable metadata both.
     *
     * @throws FileStoreException
     */
    public function has(string $id): bool
    {
        if (!self::isValidId($id)) {
            return false;
        }
        try {
            $path = $this->path($id);

            return $this->readMetadata($path) !== null && $this->filesystem->fileExists($path);
        } catch (FilesystemException $e) {
            throw new FileStoreException('The file could not be checked.', 0, $e);
        }
    }

    /**
     * The id of every file in the store, one at a time as the filesystem lists its directories (nothing is held but the id being yielded; on object
     * storage that is one listing request per page of keys). A `.file` that is not where its id puts it is not a file of the store and is left out;
     * whether the file also has readable metadata is find()'s to say.
     *
     * @return \Generator<int, string> The file ids, in the order the filesystem lists them
     * @throws FileStoreException when the filesystem cannot be listed
     */
    public function ids(): \Generator
    {
        $directory = $this->directory instanceof \Closure ? ($this->directory)() : $this->directory;
        try {
            foreach ($this->filesystem->listContents($directory, true) as $item) {
                $path = $item->path();
                if (!$item->isFile() || !str_ends_with($path, '.file')) {
                    continue;
                }
                $id = basename($path, '.file');
                $expected = self::pathIn('', $id);
                if ($expected !== null && str_ends_with($path, $expected)) {
                    yield $id;
                }
            }
        } catch (FilesystemException $e) {
            throw new FileStoreException('The files could not be listed.', 0, $e);
        }
    }

    /**
     * The path of the file's `.file` within the filesystem.
     *
     * @throws \InvalidArgumentException for an invalid id
     */
    public function path(string $id): string
    {
        if (!self::isValidId($id)) {
            throw new \InvalidArgumentException('Not a file id.');
        }
        $directory = $this->directory instanceof \Closure ? ($this->directory)() : $this->directory;

        return self::pathIn($directory, $id) ?? throw new \InvalidArgumentException('Not a file id.');
    }

    /**
     * Where a file's `.file` is within a folder of the upload directory: how a file id maps to a path (null for an id that is not one).
     */
    public static function pathIn(string $directory, string $id): ?string
    {
        if (!self::isValidId($id)) {
            return null;
        }

        return $directory . '/' . $id[0] . '/' . $id[1] . '/' . $id[2] . '/' . $id[3] . '/' . $id . '.file';
    }

    /**
     * Whether a stream can be seeked, tried and not taken from its flag (a stream from a wrapper written in PHP reports it can until a seek fails).
     *
     * @param resource $stream The stream to test; its position is not changed
     */
    private static function canSeek($stream): bool
    {
        return (stream_get_meta_data($stream)['seekable'] ?? false) && @fseek($stream, 0, SEEK_CUR) === 0;
    }

    /**
     * Whether the text has the shape of a file id: 24 or 32 hexadecimal characters.
     */
    private static function isValidId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * The path of the metadata file (`.data`) that goes with a file's `.file` path.
     */
    private function dataPath(string $path): string
    {
        return substr($path, 0, -strlen('.file')) . '.data';
    }

    /**
     * The file's metadata; null when it has none that can be read: no `.data`, or one that is not a JSON array. One request: the file is read, and only a
     * read that fails is asked whether the `.data` is there (a `.data` that is not there is no metadata; one that is there and cannot be read is an error).
     *
     * @return array<string, mixed>|null The decoded metadata, or null when there is none that can be read
     * @throws FilesystemException when the metadata is there and cannot be read
     */
    private function readMetadata(string $path, ?string $logId = null): ?array
    {
        $dataPath = $this->dataPath($path);
        if ($this->filesystem instanceof ObjectReader) {
            $contents = $this->filesystem->readIfExists($dataPath);
        } else {
            try {
                $contents = $this->filesystem->read($dataPath);
            } catch (UnableToReadFile $e) {
                if ($this->filesystem->fileExists($dataPath)) {
                    throw $e;
                }

                return null;
            }
        }
        if ($contents === null) {
            return null;
        }
        $decoded = json_decode($contents, true);
        if (!is_array($decoded) && $logId !== null && $this->logger !== null && !isset($this->loggedBroken[$logId])) {
            // The metadata is there and is not metadata: the file is not served. The id is all the log says.
            $this->loggedBroken[$logId] = true;
            ($this->logger)()->warning('The metadata of the stored file ' . $logId . ' cannot be read, so the file is not served.');
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The size and modification time of the bytes; null when they are not there. A filesystem that is object storage says both in one request.
     *
     * @throws FilesystemException
     */
    private function stat(string $path): ?FileAttributes
    {
        if ($this->filesystem instanceof ObjectReader) {
            return $this->filesystem->stat($path);
        }
        if (!$this->filesystem->fileExists($path)) {
            return null;
        }
        $size = $this->filesystem->fileSize($path);
        try {
            $modified = $this->filesystem->lastModified($path);
        } catch (FilesystemException) {
            $modified = null;
        }

        return new FileAttributes($path, $size, null, $modified);
    }
}
