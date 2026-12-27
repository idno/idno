<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Common\Entity;
use Idno\Core\DataConcierge;
use Idno\Entities\User;
use IdnoPlugins\Moderation\Entities\LogEntry;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use IdnoPlugins\Moderation\Entities\Record;
use IdnoPlugins\Moderation\Entities\Report;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * The moderation records (cases, reports, log entries): how they are stored and found, and what is asked of them. Nothing here checks who is asking.
 * What it returns is shown to administrators only, and a page that shows it asks `Members` and `Handling` first.
 *
 * The records are read with access control switched off (`unrestricted()`): a member filing a report must find the open case about the same thing,
 * and only an administrator may be shown one. Their field names are Idno 1.9's, the references in them are record ids (`ModerationCase`).
 */
#[Autoconfigure(public: true)]
final class Records
{
    /**
     * Takes the data store and the rules that say which administrator may handle which case.
     */
    public function __construct(private readonly DataConcierge $db, private readonly Handling $handling)
    {
    }

    /**
     * Runs a lookup that must find moderation records, or content that is hidden, whoever is signed in. What it returns must never be shown to anyone
     * but an administrator, unless the caller has checked that the viewer may see it.
     */
    public function unrestricted(callable $lookup): mixed
    {
        $before = $this->db->getIgnoreAccess();
        $this->db->setIgnoreAccess(true);
        try {
            return $lookup();
        } finally {
            $this->db->setIgnoreAccess($before);
        }
    }

    /**
     * Finds moderation records of a class, whoever is signed in.
     *
     * @template T of Record
     * @param class-string<T> $class The record class to look for
     * @param array<string, mixed> $search The fields the records must have, as for the entity finders; empty finds every one
     * @param int $limit The most records to return
     * @param int $offset How many matching records to skip first
     * @return list<T> The records found; empty when there are none
     */
    public function find(string $class, array $search = [], int $limit = 1000, int $offset = 0): array
    {
        return $this->unrestricted(function () use ($class, $search, $limit, $offset): array {
            $found = $class::get($search, [], $limit, $offset);

            return is_array($found) ? array_values($found) : [];
        });
    }

    /**
     * The case with this record id, or null when there is none or the id names something that is not a case.
     */
    public function load(string $id): ?ModerationCase
    {
        $found = $this->loadAny($id);

        return $found instanceof ModerationCase ? $found : null;
    }

    /**
     * The moderation record (of any class) with this record id, or null when the id is not an id or names something else.
     */
    private function loadAny(string $id): ?Record
    {
        if (!Text::isId($id)) {
            return null;
        }
        $found = $this->unrestricted(static fn (): mixed => Entity::getByID($id));

        return $found instanceof Record ? $found : null;
    }

    /** The case that is open about the thing a key names, if any */
    public function openCaseFor(string $key): ?ModerationCase
    {
        foreach ($this->find(ModerationCase::class, ['target_key' => $key, 'status' => ModerationCase::OPEN], 5) as $case) {
            if ($case->isOpen()) {
                return $case;
            }
        }

        return null;
    }

    /**
     * The revision a case has in the store this moment (a read of the stored record, not of a copy loaded earlier), or null when it is gone: an
     * action asks right before it writes, so that two administrators who both opened a case cannot both decide it.
     */
    public function storedRevision(string $id): ?int
    {
        if (!Text::isId($id)) {
            return null;
        }
        $record = $this->unrestricted(fn (): mixed => $this->db->getRecord($id));
        if (!is_array($record) && !is_object($record)) {
            return null;
        }
        $record = (array) $record;

        return (int) ($record['revision'] ?? 0);
    }

    /**
     * Saves the outcome of an administrator's action on a case, only if the case is still as it was when they began (nobody decided it meanwhile): the
     * stored revision is read again here, after the slow steps of the action, right before the write. Notes added meanwhile are kept.
     *
     * @return bool false when the case was changed by someone else: nothing is written
     */
    public function saveDecision(ModerationCase $case): bool
    {
        if ($this->storedRevision((string) $case->getID()) !== (int) $case->revision) {
            return false;
        }
        $this->mergeStoredNotes($case);

        return $this->saveCase($case);
    }

    /** Saves a case after a note was added to it, keeping the notes others added meanwhile (the revision stays) */
    public function saveNote(ModerationCase $case): bool
    {
        $this->mergeStoredNotes($case);

        return (bool) $case->save();
    }

    /** Adds to the case's notes those the store has and it lacks (a note is told by its time, author and text), oldest first */
    private function mergeStoredNotes(ModerationCase $case): void
    {
        $id = (string) $case->getID();
        $record = Text::isId($id) ? $this->unrestricted(fn (): mixed => $this->db->getRecord($id)) : null;
        $stored = is_array($record) || is_object($record) ? ((array) $record)['notes'] ?? [] : [];
        $notes = is_array($case->notes) ? $case->notes : [];
        $known = [];
        foreach ($notes as $note) {
            $known[($note['time'] ?? '') . '|' . ($note['by'] ?? '') . '|' . ($note['text'] ?? '')] = true;
        }
        foreach (is_array($stored) ? $stored : [] as $note) {
            if (is_array($note) && !isset($known[($note['time'] ?? '') . '|' . ($note['by'] ?? '') . '|' . ($note['text'] ?? '')])) {
                $notes[] = $note;
            }
        }
        usort($notes, static fn ($a, $b): int => (int) ($a['time'] ?? 0) <=> (int) ($b['time'] ?? 0));
        $case->notes = $notes;
    }

    /** Saves a case that changes what an action depends on: the revision goes up. */
    public function saveCase(ModerationCase $case): bool
    {
        $case->revision = (int) $case->revision + 1;

        return (bool) $case->save();
    }

    /**
     * The cases an administrator handles, sorted for the queue: open ones with urgent reasons first and then the oldest first; resolved ones newest first.
     *
     * @return list<ModerationCase> The cases with this status that the viewer may handle, in queue order
     */
    public function cases(string $status, User $viewer): array
    {
        $cases = array_values(array_filter(
            $this->find(ModerationCase::class, ['status' => $status], 5000),
            fn (ModerationCase $case): bool => $case->status === $status && $this->handling->canHandle($viewer, $case)
        ));
        if ($status === ModerationCase::OPEN) {
            usort($cases, static fn (ModerationCase $a, ModerationCase $b): int => [empty($a->urgent) ? 1 : 0, (int) $a->first_reported] <=> [empty($b->urgent) ? 1 : 0, (int) $b->first_reported]);
        } else {
            usort($cases, static fn (ModerationCase $a, ModerationCase $b): int => (int) $b->resolved_at <=> (int) $a->resolved_at);
        }

        return $cases;
    }

    /**
     * How many open cases an administrator handles, counted by the store (every page of the plugin's menu asks): the open cases, less those about the
     * administrator themself, which they are never shown (see Handling).
     */
    public function countOpen(User $viewer): int
    {
        if (empty($viewer->admin) || $viewer->isBanned() || $viewer->isClosed()) {
            return 0;
        }
        // (counted on the records, which are counted whoever is signed in: an entity count would apply the viewer's access)
        $open = (int) $this->db->countRecords(['entity_subtype' => ModerationCase::class, 'status' => ModerationCase::OPEN]);
        $about = (int) $this->db->countRecords(['entity_subtype' => ModerationCase::class, 'status' => ModerationCase::OPEN, 'subject_uuid' => (string) $viewer->getID()]);

        return max(0, $open - $about);
    }

    /**
     * Every case about a member (a record id), newest first
     *
     * @return list<ModerationCase> The cases about the member, newest first; empty for an empty id
     */
    public function casesAbout(string $subjectId): array
    {
        if ($subjectId === '') {
            return [];
        }
        $cases = $this->find(ModerationCase::class, ['subject_uuid' => $subjectId], 1000);
        usort($cases, static fn (ModerationCase $a, ModerationCase $b): int => (int) $b->first_reported <=> (int) $a->first_reported);

        return $cases;
    }

    /**
     * The reports filed on a case.
     *
     * @return list<Report> the reports on a case, oldest first
     */
    public function reportsOf(ModerationCase $case): array
    {
        $reports = $this->find(Report::class, ['case_id' => (string) $case->getID()]);
        usort($reports, static fn (Report $a, Report $b): int => $a->created <=> $b->created);

        return $reports;
    }

    /** The member who made a report, if they still exist on this site */
    public function reporterOf(Report $report): ?User
    {
        return Members::find((string) $report->reporter_uuid);
    }

    /** The member a case is about, if they are a member of this site and still exist */
    public function subjectOf(ModerationCase $case): ?User
    {
        return Members::find((string) $case->subject_uuid);
    }

    /**
     * The reported post (for a comment: the post it is on), whatever its state; null for a profile case or one that no longer exists.
     */
    public function targetEntityOf(ModerationCase $case): ?Entity
    {
        $id = (string) $case->target_uuid;
        if ($case->target_type === 'profile' || !Text::isId($id)) {
            return null;
        }
        $entity = $this->unrestricted(static fn (): mixed => Entity::getByID($id));

        return ($entity instanceof Entity && !($entity instanceof User) && !($entity instanceof Record)) ? $entity : null;
    }

    /**
     * How a member has used reporting: how many reports they have filed, and how many of those were dismissed
     *
     * @return array{filed: int, dismissed: int} The reports the member filed, and how many of their cases were dismissed; reports on cases the viewer may not handle are left out
     */
    public function reporterRecord(string $reporterId, ?User $viewer = null): array
    {
        $filed = 0;
        $dismissed = 0;
        foreach ($this->find(Report::class, ['reporter_uuid' => $reporterId], 1000) as $report) {
            $case = $this->load((string) $report->case_id);
            // (a report about the administrator who is looking is not counted: they are never shown it, and a count would tell them it exists)
            if ($viewer !== null && $case !== null && !$this->handling->canHandle($viewer, $case)) {
                continue;
            }
            $filed++;
            if ($case !== null && $case->outcome === 'dismissed') {
                $dismissed++;
            }
        }

        return ['filed' => $filed, 'dismissed' => $dismissed];
    }

    /**
     * One page of the banned members, most recently banned first within the page. The store finds them (a query on the ban), so a site with many members
     * loads none of the others.
     *
     * @return list<User> The banned members of the page, most recently banned first
     */
    public function bannedMembers(int $limit = 50, int $offset = 0): array
    {
        $banned = [];
        foreach ($this->unrestricted(static fn (): mixed => User::get(['banned' => ['$gt' => 0]], [], max(1, $limit), max(0, $offset))) ?: [] as $user) {
            if ($user instanceof User && $user->isBanned()) {
                $banned[] = $user;
            }
        }
        usort($banned, static fn (User $a, User $b): int => (int) $b->banned <=> (int) $a->banned);

        return $banned;
    }

    /** How many members are banned (counted by the store) */
    public function countBanned(): int
    {
        return (int) $this->db->countRecords(['entity_subtype' => User::class, 'banned' => ['$gt' => 0]]);
    }

    /**
     * Writes a line of the log. Nothing a reporter typed is ever written here.
     */
    public function log(?User $actor, string $action, ?ModerationCase $case, string $detail = '', ?User $subject = null): LogEntry
    {
        $entry = new LogEntry();
        $entry->actor_uuid = $actor !== null ? (string) $actor->getID() : '';
        $entry->actor_name = $actor !== null ? Text::clean($actor->getTitle(), 200) : '';
        $entry->action = $action;
        $entry->case_id = $case !== null ? (string) $case->getID() : '';
        $entry->subject_uuid = $subject !== null ? (string) $subject->getID() : ($case !== null ? (string) $case->subject_uuid : '');
        $entry->subject_name = $subject !== null ? Text::clean($subject->getTitle(), 200) : ($case !== null ? (string) $case->subject_name : '');
        $entry->detail = Text::clean($detail, 500);
        $entry->at = microtime(true); // 'created' is in whole seconds: this keeps the order of what happens within one
        $entry->save();

        return $entry;
    }

    /**
     * The entries of the moderation log.
     *
     * @param array<string, mixed> $search The fields the entries must have; empty finds every entry
     * @param int $limit The most entries to return
     * @return list<LogEntry> newest first
     */
    public function logEntries(array $search = [], int $limit = 200): array
    {
        $entries = $this->find(LogEntry::class, $search, $limit);
        usort($entries, static fn (LogEntry $a, LogEntry $b): int => [(int) $b->created, (float) $b->at] <=> [(int) $a->created, (float) $a->at]);

        return $entries;
    }
}
