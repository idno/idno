<?php

declare(strict_types=1);

namespace Idno\Upgrade;

/**
 * Where the copy of a 1.x database stands (LegacyDataCopier::progress()).
 *
 *  - $collections: per 1.x collection (entities, reader, site, config), `source` the rows its
 *    table held when the upgrade began (0 before), `copied` the rows copied into the new schema (for `config`, 1
 *    when a document became the settings), `rejected` the rows kept in `idno_upgrade_rejects`
 *    instead, and `done` whether every row counted in `source` has been copied or rejected. A
 *    source row deleted after it was copied stays counted in `copied`, so `copied + rejected` can
 *    exceed `source`.
 *  - $complete: the 1.x tables were renamed `legacy_<name>` and the copy verified against them:
 *    `completed_at` is set for every collection.
 *  - $error: what stopped the last step, as a PublicMessage's text (safe to show to anyone), or
 *    null (a step that works clears it). Also an impossible state found from the tables alone, when
 *    no step could store it (no progress row).
 *  - $errorDetail: the private detail of that error (an exception's class and message, which may
 *    hold a uuid or a driver message), for the log and `idno:upgrade` only; null when there is none.
 *  - $cursors: per collection its copy, verify and convert cursors (`position`, `verify_cursor`,
 *    `convert_cursor`): they hold uuids, so they are for telling whether a step moved, never for display.
 *  - $phase: NOT_STARTED (no step has run), COPYING (copying the 1.x tables, or about to rename
 *    them), VERIFYING (renamed `legacy_<name>`; checking every source row against the copy),
 *    CONVERTING (every row checked; the references to other records are being turned from public ids
 *    into record ids, the stored files marked) or COMPLETE. "Stopped with an error" is $error !== null in any phase but COMPLETE.
 *  - $noLegacyDatabase: there is nothing to upgrade here: no table of a 1.x database (under its own
 *    name or renamed `legacy_<name>`) and no upgrade begun. step() then does nothing at all.
 *  - $notice: why the last step could not move on although nothing is wrong, as a PublicMessage's
 *    text (PublicMessage::tablesInUse(): the rename waited for the 1.x tables and gave up), or null.
 *    Never an error: the next step tries again. Only the step that waited reports it.
 *  - $reports: lines the step that made this object has to say besides the counts (the folder the uploaded files were read from, what was converted),
 *    for `idno:upgrade`; never shown on the page.
 *
 * A value object, not a container service.
 */
final class UpgradeProgress
{
    public const NOT_STARTED = 'not started';

    public const COPYING = 'copying';

    public const VERIFYING = 'verifying';

    public const CONVERTING = 'converting';

    public const COMPLETE = 'complete';

    /**
     * Holds how far the upgrade is; each value is described in the class comment above.
     *
     * @param array<string, array{source: int, copied: int, rejected: int, done: bool}> $collections Each 1.x collection's row counts and whether it is done
     * @param bool $complete Whether the upgrade has finished
     * @param string|null $error What stopped the last step, as text that is safe to show; null when nothing did
     * @param self::NOT_STARTED|self::COPYING|self::VERIFYING|self::CONVERTING|self::COMPLETE $phase Which stage the upgrade is in
     * @param bool $noLegacyDatabase Whether there is no 1.x database to upgrade
     * @param string|null $errorDetail The private detail of the error, for the log and the command only
     * @param array<string, array{position: ?string, verify_cursor: ?string, convert_cursor: ?string}> $cursors Each collection's copy, verify and convert positions
     * @param string|null $notice Why the last step could not move on although nothing is wrong, as text; null when there is no such reason
     * @param list<string>                                                                    $reports Lines the step has to say besides the counts, for the command
     */
    public function __construct(
        public readonly array $collections,
        public readonly bool $complete,
        public readonly ?string $error,
        public readonly string $phase = self::NOT_STARTED,
        public readonly bool $noLegacyDatabase = false,
        public readonly ?string $errorDetail = null,
        public readonly array $cursors = [],
        public readonly ?string $notice = null,
        public readonly array $reports = [],
    )
    {
    }

    /**
     * The same progress with the lines of the step that made it.
     *
     * @param list<string> $reports The lines the step has to say besides the counts
     *
     * @return self A copy of this progress with these reports
     */
    public function withReports(array $reports): self
    {
        return new self($this->collections, $this->complete, $this->error, $this->phase, $this->noLegacyDatabase, $this->errorDetail, $this->cursors, $this->notice, $reports);
    }

    /**
     * How far one collection's copy is, in the one wording the page, the runner and the command
     * share (the page's script repeats it): `1500 of 12000 copied`, `, 3 not carried over` when
     * there are rejects.
     *
     * @param array{source: int, copied: int, rejected: int} $counts One collection's row counts: rows in the source, rows copied, rows rejected
     *
     * @return string The counts as one phrase
     */
    public static function countText(array $counts): string
    {
        return ($counts['copied'] + $counts['rejected']) . ' of ' . $counts['source'] . ' copied'
            . ($counts['rejected'] > 0 ? ', ' . $counts['rejected'] . ' not carried over' : '');
    }

    /**
     * The progress line of one collection: `entities: 1500 of 12000 copied`.
     *
     * @param string $collection The collection's name
     * @param array{source: int, copied: int, rejected: int} $counts One collection's row counts: rows in the source, rows copied, rows rejected
     *
     * @return string The collection's name, a colon and the counts' phrase
     */
    public static function line(string $collection, array $counts): string
    {
        return $collection . ': ' . self::countText($counts);
    }
}
