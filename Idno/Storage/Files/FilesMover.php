<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

use AsyncAws\Core\Exception\Http\HttpException;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;

/**
 * Moves the files of one folder of the upload directory from one store to another, under the same paths, and checks what it wrote.
 *
 * What it walks is the SOURCE's own listing of the folder (streamed: no list of names is held), not the site's records, so a file no record
 * names any more is carried too. A file is the pair `<id>.file` (bytes) and `<id>.data` (metadata) in `a/b/c/d/` (the letters the id begins
 * with); the pair is met at its bytes. Bytes with no metadata, metadata with no bytes, and any object that is not of that layout are copied
 * as they are and counted and named (nothing is dropped), but they are never removed from the source: bytes without metadata may be an
 * upload that is half done on a site that is running.
 *
 * Each object, the bytes first and the metadata last (so that the target never shows a file that is not whole, as the store's own writes):
 *  1. The target's object is looked at (one request). When it has the size of the source's, both are read and hashed (SHA-256), and when the
 *     hashes are the same the object is already there and is left. Anything else is written over (and counted as replaced).
 *  2. It is written from a stream (memory is bounded; on object storage a stream that cannot seek is first spooled to a temporary file).
 *  3. It is verified: the target's size, then the source and the target are read again and hashed; the sizes and the hashes must be the
 *     source's, and the source's size must be the one the listing gave (a source that changed while it was read is not trusted). An object
 *     that is not the same is removed from the target and reported, the source is kept.
 * An object costs, when it has to be written, two reads of the source, one of the target and one write; when it is already there, one read of
 * each side. The ETag of a service is not used: it is the MD5 only for some uploads, and not at all with some encryption.
 *
 * With `$deleteSource`, a file (a pair) is removed from the source only once both of its objects are on the target and verified, and only if
 * the source's two objects are still as they were when the copy began (size and date); the metadata is removed first, so a file half removed is
 * a file that is not there, never bytes with no metadata. Empty directories on a local source are left. Nothing is ever removed in a dry run.
 *
 * Stops (`aborted`) after `MOST_FAILURES_IN_A_ROW` objects in a row that failed: a target or a source that does not work. A listing that
 * fails ends the run (`listingFailed`). Neither a message of the service nor a path with control characters reaches a result unchanged.
 */
final class FilesMover
{
    /** Objects between two reports of progress */
    public const PROGRESS_EVERY = 100;

    public const MOST_FAILURES_IN_A_ROW = 5;

    private const CHUNK = 1048576;

    /** How much of a stream that cannot seek is held in memory while it is copied to a temporary file */
    private const SPOOL_MEMORY = 2097152;

    private const OK = 'ok';

    private const THERE = 'there';

    private const WOULD = 'would';

    private const BAD = 'bad';

    private const GONE = 'gone';

    private int $failuresInARow = 0;

    /**
     * The stems of the pairs this run has met at their bytes, in the directory being listed (a file's objects share one): a directory lists its
     * entries in any order, so the metadata of a pair that was moved and removed can be listed after it. Emptied when the listing moves to another
     * directory, so it holds at most the pairs of one directory.
     *
     * @var array<string, true>
     */
    private array $metPairs = [];

    private string $metIn = '';

    /**
     * Keeps the two stores to move between, the folder to move and the options of the move.
     *
     * @param string                          $folder   the folder of the site's files in both stores
     * @param \Closure(FilesMoveResult): void|null $progress called every `PROGRESS_EVERY` objects
     * @param \Closure(string): void|null     $trace    called with a line for each object (the path is raw: the caller makes it printable)
     */
    public function __construct(
        private readonly FilesystemOperator $source,
        private readonly FilesystemOperator $target,
        private readonly string $folder,
        private readonly bool $dryRun = false,
        private readonly bool $deleteSource = false,
        private readonly ?\Closure $progress = null,
        private readonly ?\Closure $trace = null,
    )
    {
    }

    /**
     * Lists the folder on the source and copies each file to the target, verifying every copy before it counts.
     * Never throws for a storage failure: a failed listing is `listingFailed` on the result, and repeated failed objects set `aborted`.
     * In a dry run it writes and removes nothing and only counts what would happen.
     */
    public function run(): FilesMoveResult
    {
        $result = new FilesMoveResult();
        $prefix = rtrim($this->folder, '/') . '/';
        if ($this->deleteSource && !$this->dryRun && !$this->probeDistinct($result)) {
            return $result;
        }
        try {
            foreach ($this->source->listContents(rtrim($this->folder, '/'), true) as $item) {
                if (!$item instanceof FileAttributes || !str_starts_with($item->path(), $prefix)) {
                    continue;
                }
                $this->handle($item->path(), (int) $item->fileSize(), $result);
                if ($result->aborted) {
                    break;
                }
            }
        } catch (FilesystemException $e) {
            $result->listingFailed = self::describe($e);
        }

        return $result;
    }

    /**
     * What went wrong, said without the message of a service (it can repeat what it was sent) and with no control character: the HTTP status
     * and the service's error code when it answered, else the kind of error and its message.
     */
    public static function describe(\Throwable $e): string
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof HttpException) {
                $code = $cause->getAwsCode();

                return 'the service answered ' . $cause->getResponse()->getStatusCode() . ($code !== null && $code !== '' ? ' (' . self::plain($code, 60) . ')' : '');
            }
        }

        return (new \ReflectionClass($e))->getShortName() . ': ' . self::plain($e->getMessage(), 200);
    }

    /**
     * The text with control characters replaced by spaces and invalid UTF-8 repaired, cut to at most $bytes bytes (ending in `...` when cut).
     */
    private static function plain(string $text, int $bytes): string
    {
        $text = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'UTF-8'));

        return strlen($text) > $bytes ? mb_strcut($text, 0, $bytes - 3, 'UTF-8') . '...' : $text;
    }

    /**
     * Deals with one object found on the source: an object of the files layout is copied with the object it is paired with (the bytes and their metadata),
     * any other object is copied by itself; with `deleteSource` a finished pair is then removed from the source.
     */
    private function handle(string $path, int $size, FilesMoveResult $result): void
    {
        $layout = $this->layout($path);
        if ($layout === null) {
            ++$result->others;
            $result->note('others', $path);
            $this->copyObject($path, $size, $result);

            return;
        }
        [$id, $extension] = $layout;
        $stem    = substr($path, 0, -strlen($extension) - 1);
        if (dirname($path) !== $this->metIn) {
            $this->metIn    = dirname($path);
            $this->metPairs = [];
        }
        $sibling = $stem . '.' . ($extension === 'file' ? 'data' : 'file');

        try {
            $other = self::stat($this->source, $sibling);
        } catch (\Throwable $e) {
            $this->fail($result, $path, 'the object next to it could not be looked at', $e);
            $this->track(true, $result);

            return;
        }
        if ($extension === 'data') {
            // A pair is met at its bytes. Metadata with no bytes is copied, and no file.
            if ($other === null && !isset($this->metPairs[$stem])) {
                ++$result->orphanData;
                $result->note('metadata with no bytes', $path);
                $this->copyObject($path, $size, $result);
            }

            return;
        }
        if ($other === null && $this->deleteSource && !$this->dryRun && $this->finishStranded($path, $stem, $size, $result)) {
            return;
        }
        if ($other === null) {
            ++$result->orphanFiles;
            $result->note('bytes with no metadata', $path);
            $this->copyObject($path, $size, $result);

            return;
        }

        ++$result->pairs;
        $this->metPairs[$stem] = true;
        $before = null;
        if ($this->deleteSource && !$this->dryRun) {
            try {
                $before = [self::stat($this->source, $path), $other];
            } catch (\Throwable $e) {
                $this->fail($result, $path, 'the file could not be looked at', $e);
                $this->track(true, $result);

                return;
            }
        }
        $bytes = $this->copyObject($path, $size, $result);
        if ($bytes !== self::GONE && $bytes !== self::BAD) {
            $data = $this->copyObject($sibling, $other['size'], $result);
            if (($data === self::OK || $data === self::THERE) && ($bytes === self::OK || $bytes === self::THERE)) {
                ++$result->pairsDone;
                if ($before !== null) {
                    $this->deletePair($path, $sibling, $before, $result);
                }
            }
        }
    }

    /**
     * Before anything is removed, proves by effect that the target is not the store the files are in under another name (an endpoint spelled
     * another way, a second mount of one directory): a marker with a random name is written to the target, and the source is asked whether it
     * can see it. The marker is removed either way. Two requests and a delete on object storage.
     *
     * @return bool false when nothing may be removed (the result says why)
     */
    private function probeDistinct(FilesMoveResult $result): bool
    {
        $marker = rtrim($this->folder, '/') . '/.idno-move-' . bin2hex(random_bytes(16));
        $seen   = true;
        try {
            $this->target->write($marker, bin2hex(random_bytes(8)));
            try {
                $seen = $this->source->fileExists($marker);
            } finally {
                try {
                    $this->target->delete($marker);
                } catch (\Throwable) {
                    $result->note('could not be removed from the target', $marker);
                }
            }
        } catch (\Throwable $e) {
            ++$result->failed;
            $result->aborted = true;
            $result->note('failed', 'the target could not be shown to be another store than the source (' . self::describe($e) . ')');

            return false;
        }
        if ($seen) {
            $result->sameStore = true;

            return false;
        }

        return true;
    }

    /**
     * Bytes on the source with no metadata, whose metadata is on the target: an earlier run removed the metadata and then could not remove the bytes.
     * When the bytes are on the target and the same, they are removed now, so a rerun finishes the job. Bytes whose metadata is nowhere are not this:
     * they may be an upload under way.
     *
     * @return bool whether the object was dealt with here
     */
    private function finishStranded(string $path, string $stem, int $size, FilesMoveResult $result): bool
    {
        try {
            if (self::stat($this->target, $stem . '.data') === null) {
                return false;
            }
            $before = self::stat($this->source, $path);
        } catch (\Throwable $e) {
            $this->fail($result, $path, 'the object could not be looked at', $e);
            $this->track(true, $result);

            return true;
        }
        $outcome = $this->copyObject($path, $size, $result);
        if ($before === null || ($outcome !== self::OK && $outcome !== self::THERE)) {
            return true;
        }
        try {
            if (self::stat($this->source, $path) != $before) {
                ++$result->keptChanged;
                $result->note('kept: changed during the move', $path);

                return true;
            }
            $this->source->delete($path);
            ++$result->strandedRemoved;
            $this->say('deleted    ' . $path . ' (its metadata was removed by an earlier run)');
        } catch (\Throwable $e) {
            ++$result->deleteFailed;
            $result->note('could not be deleted from the source', $path . ' (' . self::describe($e) . ')');
        }

        return true;
    }

    /**
     * Works out whether a path is an object of the files layout (`a/b/c/d/<id>.file` or `.data`, the folders being the id's first four characters).
     *
     * @return array{0: string, 1: string}|null the id and the extension (`file` or `data`) of an object of the layout, else null
     */
    private function layout(string $path): ?array
    {
        $below = substr($path, strlen(rtrim($this->folder, '/')) + 1);
        if (preg_match('#\A([A-Za-z0-9])/([A-Za-z0-9])/([A-Za-z0-9])/([A-Za-z0-9])/([A-Fa-f0-9]{24}(?:[A-Fa-f0-9]{8})?)\.(file|data)\z#', $below, $m) !== 1) {
            return null;
        }
        // The path of an id is built from the id's own first four characters, exactly
        if ($m[5][0] !== $m[1] || $m[5][1] !== $m[2] || $m[5][2] !== $m[3] || $m[5][3] !== $m[4]) {
            return null;
        }

        return [$m[5], $m[6]];
    }

    /**
     * Copies one object and says what became of it: OK (written and verified), THERE (already there and the same), WOULD (a dry run:
     * it would be written), BAD (it could not be, or did not read back the same), GONE (the site removed it meanwhile).
     */
    private function copyObject(string $path, int $size, FilesMoveResult $result): string
    {
        ++$result->objects;
        $result->bytesSeen += $size;
        $outcome = $this->copy($path, $size, $result);
        $this->track($outcome === self::BAD, $result);
        if ($this->progress !== null && $result->objects % self::PROGRESS_EVERY === 0) {
            ($this->progress)($result);
        }

        return $outcome;
    }

    /**
     * Copies the object unless the target already has the same bytes, then reads both back and compares them. Returns one of the outcome constants
     * (OK, THERE, WOULD, BAD or GONE) and counts the result in $result.
     */
    private function copy(string $path, int $size, FilesMoveResult $result): string
    {
        $replaces = false;
        try {
            $there = self::stat($this->target, $path);
            if ($there !== null) {
                if ($there['size'] === $size) {
                    [$sourceHash, $sourceBytes] = $this->hash($this->source, $path);
                    [$targetHash, $targetBytes] = $this->hash($this->target, $path);
                    if ($sourceHash === $targetHash && $sourceBytes === $targetBytes && $sourceBytes === $size) {
                        ++$result->alreadyThere;
                        $result->bytesThere += $sourceBytes;
                        $this->say('there      ' . $path);

                        return self::THERE;
                    }
                }
                $replaces = true;
            }
            if ($this->dryRun) {
                ++$result->wouldCopy;
                $result->bytesToCopy += $size;
                if ($replaces) {
                    ++$result->wouldReplace;
                }
                $this->say('would copy ' . $path);

                return self::WOULD;
            }

            $this->write($path);
            [$sourceHash, $sourceBytes] = $this->hash($this->source, $path);
            $written = self::stat($this->target, $path);
            [$targetHash, $targetBytes] = $this->hash($this->target, $path);
        } catch (\Throwable $e) {
            try {
                if (self::stat($this->source, $path) === null) {
                    ++$result->vanished;
                    $this->say('vanished   ' . $path);

                    return self::GONE;
                }
            } catch (\Throwable) {
                // The source cannot be asked either: it is a failure
            }
            $this->fail($result, $path, $this->dryRun ? 'it could not be compared with the target' : 'it could not be copied', $e);

            return self::BAD;
        }

        if ($sourceHash !== $targetHash || $sourceBytes !== $targetBytes || $written === null || $written['size'] !== $sourceBytes || $sourceBytes !== $size) {
            ++$result->mismatched;
            $result->note('did not match', $path);
            $this->say('MISMATCH   ' . $path);
            try {
                $this->target->delete($path);
            } catch (\Throwable) {
                $result->note('could not be removed from the target', $path);
            }

            return self::BAD;
        }
        ++$result->copied;
        $result->bytesCopied += $sourceBytes;
        if ($replaces) {
            ++$result->replaced;
        }
        $this->say('copied     ' . $path);

        return self::OK;
    }

    /**
     * Removes a copied pair from the source, unless either object changed since the copy began (then it is kept and counted).
     *
     * @param array{0: array{size: int, modified: int|null}|null, 1: array{size: int, modified: int|null}} $before the source's bytes and metadata as they were when the copy began
     */
    private function deletePair(string $filePath, string $dataPath, array $before, FilesMoveResult $result): void
    {
        try {
            $now = [self::stat($this->source, $filePath), self::stat($this->source, $dataPath)];
            if ($now[0] === null || $now[1] === null || $now[0] != $before[0] || $now[1] != $before[1]) {
                ++$result->keptChanged;
                $result->note('kept: changed during the move', $filePath);
                $this->say('kept       ' . $filePath);

                return;
            }
            $this->source->delete($dataPath);
            $this->source->delete($filePath);
            ++$result->deleted;
            $this->say('deleted    ' . $filePath);
        } catch (\Throwable $e) {
            ++$result->deleteFailed;
            $result->note('could not be deleted from the source', $filePath . ' (' . self::describe($e) . ')');
        }
    }

    /**
     * Counts and notes a failed object in the result and says so to the trace.
     */
    private function fail(FilesMoveResult $result, string $path, string $what, \Throwable $e): void
    {
        ++$result->failed;
        $result->note('failed', $path . ': ' . $what . ' (' . self::describe($e) . ')');
        $this->say('FAILED     ' . $path);
    }

    /**
     * Counts the objects that failed in a row: a store that does not work fails every object, and the move stops instead of trying them all.
     */
    private function track(bool $failed, FilesMoveResult $result): void
    {
        $this->failuresInARow = $failed ? $this->failuresInARow + 1 : 0;
        if ($this->failuresInARow >= self::MOST_FAILURES_IN_A_ROW) {
            $result->aborted = true;
        }
    }

    /**
     * Gives a line to the trace callback, when there is one.
     */
    private function say(string $line): void
    {
        if ($this->trace !== null) {
            ($this->trace)($line);
        }
    }

    /**
     * Writes the object to the target from a stream of the source.
     *
     * @throws FilesystemException
     */
    private function write(string $path): void
    {
        $stream = $this->source->readStream($path);
        $spool  = null;
        try {
            // The client of an object store reads a body twice (to sign it, then to send it) and seeks back: a stream that cannot is spooled first
            if ($this->target instanceof ObjectReader && !self::canSeek($stream)) {
                $spool = fopen('php://temp/maxmemory:' . self::SPOOL_MEMORY, 'w+b');
                if ($spool === false || stream_copy_to_stream($stream, $spool) === false || !rewind($spool)) {
                    throw new FileStoreException('The object could not be spooled.');
                }
                $this->target->writeStream($path, $spool);

                return;
            }
            $this->target->writeStream($path, $stream);
        } finally {
            if (is_resource($spool)) {
                fclose($spool);
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * The SHA-256 and the length of an object, read in chunks.
     *
     * @return array{0: string, 1: int} The hex SHA-256 digest and the number of bytes read
     * @throws FilesystemException
     */
    private function hash(FilesystemOperator $store, string $path): array
    {
        $stream = $store->readStream($path);
        try {
            $context = hash_init('sha256');
            $length  = 0;
            while (($chunk = fread($stream, self::CHUNK)) !== false && $chunk !== '') {
                hash_update($context, $chunk);
                $length += strlen($chunk);
            }

            return [hash_final($context), $length];
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Whether a stream can seek back to its start.
     *
     * @param resource $stream The stream to test
     */
    private static function canSeek($stream): bool
    {
        return (stream_get_meta_data($stream)['seekable'] ?? false) && @fseek($stream, 0, SEEK_CUR) === 0;
    }

    /**
     * The size and date of an object, or null when it is not there. One request on object storage.
     *
     * @return array{size: int, modified: int|null}|null The size in bytes and the modification time (null when the store cannot tell), or null when the object is not there
     * @throws FilesystemException
     */
    private static function stat(FilesystemOperator $store, string $path): ?array
    {
        if ($store instanceof ObjectReader) {
            $attributes = $store->stat($path);

            return $attributes === null ? null : ['size' => (int) $attributes->fileSize(), 'modified' => $attributes->lastModified()];
        }
        if (!$store->fileExists($path)) {
            return null;
        }
        $size = $store->fileSize($path);
        try {
            $modified = $store->lastModified($path);
        } catch (FilesystemException) {
            $modified = null;
        }

        return ['size' => $size, 'modified' => $modified];
    }
}
