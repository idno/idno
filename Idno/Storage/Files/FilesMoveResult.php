<?php

declare(strict_types=1);

namespace Idno\Storage\Files;

/**
 * What a move of the site's files did, counted in objects (a stored file is two: its bytes and its metadata) and bytes. A counter is added to as
 * the move goes; the names it keeps (what was odd, what failed) are the first few of each kind, not all.
 */
final class FilesMoveResult
{
    /** The most names kept of each kind */
    public const MOST_NAMES = 20;

    /** Objects looked at */
    public int $objects = 0;

    public int $bytesSeen = 0;

    /** Files with both bytes and metadata */
    public int $pairs = 0;

    /** Bytes with no metadata, and metadata with no bytes */
    public int $orphanFiles = 0;

    public int $orphanData = 0;

    /** Objects that are no part of the layout */
    public int $others = 0;

    /** Objects that were already on the target and identical */
    public int $alreadyThere = 0;

    public int $bytesThere = 0;

    /** Objects written and verified, and the bytes of them; `replaced` of them had a different object in their place */
    public int $copied = 0;

    public int $bytesCopied = 0;

    public int $replaced = 0;

    /** In a dry run: objects that would be written, the bytes of them, and how many would replace a different one */
    public int $wouldCopy = 0;

    public int $bytesToCopy = 0;

    public int $wouldReplace = 0;

    /** Objects whose copy did not read back as the source: removed from the target, kept on the source */
    public int $mismatched = 0;

    /** Objects that could not be read, written or checked */
    public int $failed = 0;

    /** Objects the site removed while the move ran */
    public int $vanished = 0;

    /** Files (pairs) removed from the source, those that could not be, and those left because they changed meanwhile */
    public int $deleted = 0;

    public int $deleteFailed = 0;

    public int $keptChanged = 0;

    /** Files that are on the target in full and verified (a pair): what `--delete-source` may remove */
    public int $pairsDone = 0;

    /** Bytes left on the source with no metadata, whose file had been verified on the target by an earlier run, that were removed now */
    public int $strandedRemoved = 0;

    /** The target turned out to be the very store the files are in, under another name: nothing was removed */
    public bool $sameStore = false;

    /** The move stopped because object after object failed */
    public bool $aborted = false;

    /** Why the source's listing stopped, when it did */
    public ?string $listingFailed = null;

    /** @var array<string, list<string>> */
    private array $names = [];

    /**
     * Remembers the name of one object under a kind of outcome (for example "failed"), for a report to show.
     * Only the first few names of each kind are kept, so a large move does not fill memory.
     */
    public function note(string $kind, string $name): void
    {
        if (count($this->names[$kind] ?? []) < self::MOST_NAMES) {
            $this->names[$kind][] = $name;
        }
    }

    /**
     * The names remembered for a kind of outcome.
     *
     * @return list<string> The names noted under the kind, at most the first few; empty when none was noted
     */
    public function names(string $kind): array
    {
        return $this->names[$kind] ?? [];
    }

    /**
     * Whether the run is finished and clean: nothing failed, nothing did not match, the listing did not stop, no file was kept on the source because it
     * changed (it still has to be moved), at least one object was looked at (a folder with nothing in it may be the wrong folder), and the target is
     * not the source.
     */
    public function ok(): bool
    {
        return $this->failed === 0 && $this->mismatched === 0 && $this->deleteFailed === 0 && $this->keptChanged === 0 && $this->objects > 0 && !$this->sameStore && !$this->aborted && $this->listingFailed === null;
    }
}
