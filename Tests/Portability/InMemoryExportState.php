<?php

declare(strict_types=1);

namespace Tests\Portability;

use Idno\Portability\ExportState;

/**
 * An ExportState that keeps its state in properties: the jobs' tests need no stored settings.
 */
final class InMemoryExportState implements ExportState
{
    public int $requested = 0;

    public bool $inProgress = false;

    public ?string $fileId = null;

    public ?string $filename = null;

    public int $created = 0;

    public int $swept = 0;

    /** @var list<string> what was called, in order */
    public array $calls = [];

    /** @var \Throwable|null thrown by finish() */
    public ?\Throwable $finishFails = null;

    /** The state held in the properties; `created` falls back to `requested` when no archive time is set. */
    public function read(): array
    {
        return ['requested' => $this->requested, 'created' => $this->created ?: $this->requested, 'inProgress' => $this->inProgress, 'fileId' => $this->fileId, 'filename' => $this->filename, 'swept' => $this->swept];
    }

    /** Records the call, and starts an export unless one started less than `$staleAfter` seconds before `$now` is running. */
    public function begin(int $now, int $staleAfter): bool
    {
        $this->calls[] = 'begin';
        if ($this->inProgress && $now - $this->requested < $staleAfter) {
            return false;
        }
        $this->requested = $now;
        $this->inProgress = true;

        return true;
    }

    /** @var list<array{id: string, kind: string, at: int}> */
    public array $tracked = [];

    /** The files tracked so far. */
    public function trackedFiles(): array
    {
        return $this->tracked;
    }

    /** Adds a file to those tracked. */
    public function trackFile(string $id, string $kind, int $at): void
    {
        $this->tracked[] = ['id' => $id, 'kind' => $kind, 'at' => $at];
    }

    /** Removes the files with the given ids from those tracked. */
    public function untrackFiles(array $ids): void
    {
        $this->tracked = array_values(array_filter($this->tracked, static fn (array $entry): bool => !in_array($entry['id'], $ids, true)));
    }

    /** Records the call and the time of the sweep. */
    public function markSwept(int $now): void
    {
        $this->calls[] = 'swept';
        $this->swept = $now;
    }

    /** Records the call, throws the failure the test set (if any), and otherwise records the archive and returns the id of the one it replaces. */
    public function finish(string $fileId, string $filename, int $created): ?string
    {
        $this->calls[] = 'finish:' . $fileId;
        if ($this->finishFails !== null) {
            throw $this->finishFails;
        }
        $previous = $this->fileId;
        $this->fileId = $fileId;
        $this->filename = $filename;
        $this->created = $created;
        $this->inProgress = false;

        return $previous;
    }

    /** Records the call and clears the running flag. */
    public function fail(): void
    {
        $this->calls[] = 'fail';
        $this->inProgress = false;
    }

    /** Records the call, forgets the archive and returns its file id (null if there was none). */
    public function forgetArchive(): ?string
    {
        $this->calls[] = 'forget';
        $previous = $this->fileId;
        $this->fileId = null;
        $this->filename = null;

        return $previous;
    }
}
