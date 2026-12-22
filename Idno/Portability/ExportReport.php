<?php

declare(strict_types=1);

namespace Idno\Portability;

/**
 * What an export had trouble with, for the mail that ends it. A value object a caller passes to the exporter,
 * not a service.
 */
final class ExportReport
{
    /** Entities whose HTML (or JSON) could not be made: they are in the archive as data only. */
    public int $unrendered = 0;

    /** Files the file store could not be asked for (it failed, as opposed to not having the file): they are not in the archive. */
    public int $filesUnread = 0;

    /** @var array<string, true> the ids of the files already counted in $filesUnread */
    private array $unreadIds = [];

    /** A file the store failed to read: counted once, however many entries use it. */
    public function fileUnread(string $id): void
    {
        if (!isset($this->unreadIds[$id])) {
            $this->unreadIds[$id] = true;
            $this->filesUnread++;
        }
    }
}
