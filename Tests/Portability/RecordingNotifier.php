<?php

declare(strict_types=1);

namespace Tests\Portability;

use Idno\Portability\ResultNotifier;

/**
 * A ResultNotifier that records what it was asked to tell, instead of mailing it.
 */
final class RecordingNotifier implements ResultNotifier
{
    /** @var list<array{string, bool}> */
    public array $imports = [];

    /** @var list<array{string, bool}> */
    public array $exports = [];

    /** @var list<int> the number of entries that could not be rendered, for each export */
    public array $unrendered = [];

    /** @var list<int> the number of files the file store failed to read, for each export */
    public array $filesUnread = [];

    /** @var list<array{imported: int, skipped: int, startedBefore: bool, stopped: bool}> the counts told for each import */
    public array $importDetails = [];

    /**
     * Records that an import finished for the member, and the counts it told.
     *
     * @param string $userUuid the member the result is for
     * @param bool $succeeded whether the import finished without failing
     * @param int $imported how many posts the import made
     * @param int $skipped how many items it did not import
     * @param bool $startedBefore whether an earlier job had started the upload and it was not run again
     * @param bool $stopped whether the import was stopped after repeated errors
     */
    public function importFinished(string $userUuid, bool $succeeded, int $imported = 0, int $skipped = 0, bool $startedBefore = false, bool $stopped = false): void
    {
        $this->imports[] = [$userUuid, $succeeded];
        $this->importDetails[] = ['imported' => $imported, 'skipped' => $skipped, 'startedBefore' => $startedBefore, 'stopped' => $stopped];
    }

    /**
     * Records that an export finished for the member, and the counts it told.
     *
     * @param string $userUuid the member the result is for
     * @param bool $succeeded whether the export finished without failing
     * @param int $unrendered how many entries could not be rendered
     * @param int $filesUnread how many files the file store failed to read
     */
    public function exportFinished(string $userUuid, bool $succeeded, int $unrendered = 0, int $filesUnread = 0): void
    {
        $this->exports[] = [$userUuid, $succeeded];
        $this->unrendered[] = $unrendered;
        $this->filesUnread[] = $filesUnread;
    }
}
