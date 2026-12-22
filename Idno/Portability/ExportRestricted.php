<?php

declare(strict_types=1);

namespace Idno\Portability;

/**
 * A kind of record that some administrators must not find in the archive they download: the moderation records about the administrator themselves,
 * which no page shows them either. An entity class that implements it is asked about each record when an administrator makes the archive on the
 * site's pages; the archive the server's operator makes at the command line holds every record.
 */
interface ExportRestricted
{
    /**
     * Whether this record is left out of the archive that this administrator exports.
     *
     * @param string $administratorId the record id of the administrator who asks for the archive
     */
    public function isHiddenFromExportBy(string $administratorId): bool;
}
