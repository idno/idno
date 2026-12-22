<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Core\UrlValidator;
use Idno\Entities\User;
use Idno\Http\Page\SiteAddresses;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Entities\LogEntry;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * What the pages of the plugin draw of a case, a member or a log entry: plain values the templates print (they are escaped there), with the addresses
 * checked. Everything in them was typed by a member or another site, or comes from a case only administrators may read.
 */
#[Autoconfigure(public: true)]
final class CaseViews
{
    public function __construct(
        private readonly Records $records,
        private readonly Reasons $reasons,
        private readonly Targets $targets,
        private readonly SiteAddresses $addresses,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * One line of the queue.
     *
     * @return array<string, mixed>
     */
    public function item(ModerationCase $case, ?ModerationCase $current = null): array
    {
        $snapshot = is_array($case->snapshot) ? $case->snapshot : [];
        $who = (string) ($snapshot['author_name'] ?? '') !== '' ? (string) $snapshot['author_name'] : (string) $case->subject_name;
        $excerpt = trim((string) ($case->target_type === 'profile' ? ($snapshot['title'] ?? '') : (($snapshot['text'] ?? '') ?: ($snapshot['title'] ?? ''))));
        $outcomes = $this->reasons->outcomes();

        return [
            'url' => $case->getAdminURL(),
            'title' => $this->title((string) $case->target_type, $who),
            'when' => (int) ($case->isOpen() ? $case->first_reported : $case->resolved_at),
            'excerpt' => mb_strlen($excerpt) > 90 ? mb_substr($excerpt, 0, 90) . '…' : $excerpt,
            'current' => $current !== null && (string) $current->getID() === (string) $case->getID(),
            'reasons' => $this->reasonPills($case),
            'report_count' => (int) $case->report_count,
            'open' => $case->isOpen(),
            'outcome' => $case->isOpen() ? '' : ($outcomes[self::endedAs($case)] ?? (string) $case->outcome),
        ];
    }

    /** How a case ended, as the key of `Reasons::outcomes()`: a removal whose content was then deleted for good ended as a deletion (the stored outcome stays `removed`, which restoring reads). */
    private static function endedAs(ModerationCase $case): string
    {
        return (string) $case->outcome === 'removed' && !empty($case->content_deleted) ? 'deleted' : (string) $case->outcome;
    }

    /**
     * A case, all of it, for an administrator.
     *
     * @return array<string, mixed>
     */
    public function detail(ModerationCase $case, User $admin): array
    {
        $snapshot = is_array($case->snapshot) ? $case->snapshot : [];
        $outcomes = $this->reasons->outcomes();
        $subject = $this->records->subjectOf($case);
        $who = (string) ($snapshot['author_name'] ?? '') !== '' ? (string) $snapshot['author_name'] : ((string) $case->subject_name !== '' ? (string) $case->subject_name : $this->translation->translate('someone'));
        $edited = $this->targets->editedSince($case);
        $earlier = array_values(array_filter(
            $this->records->casesAbout((string) $case->subject_uuid),
            static fn (ModerationCase $other): bool => (string) $other->getID() !== (string) $case->getID()
        ));
        $reports = [];
        foreach ($this->records->reportsOf($case) as $report) {
            $reporter = $this->records->reporterOf($report);
            $record = $this->records->reporterRecord((string) $report->reporter_uuid, $admin);
            $entries = is_array($report->entries) && $report->entries !== [] ? $report->entries : [['time' => $report->created, 'reason' => $report->reason, 'description' => $report->description]];
            $reports[] = [
                'name' => $reporter !== null ? strip_tags((string) $reporter->getTitle()) : (string) $report->reporter_name,
                'url' => $reporter !== null ? $this->addresses->displayUrl() . 'admin/moderation/member/' . $reporter->getID() : '',
                'filed' => $record['filed'],
                'dismissed' => $record['dismissed'],
                'entries' => array_map(fn ($entry): array => [
                    'reason' => $this->reasons->label($entry['reason'] ?? ''),
                    'urgent' => $this->reasons->isUrgent($entry['reason'] ?? ''),
                    'time' => (int) ($entry['time'] ?? 0),
                    'description' => (string) ($entry['description'] ?? ''),
                ], $entries),
            ];
        }
        $notes = [];
        foreach (is_array($case->notes) ? $case->notes : [] as $note) {
            $notes[] = ['by' => (string) ($note['by_name'] ?? ''), 'time' => (int) ($note['time'] ?? 0), 'text' => (string) ($note['text'] ?? '')];
        }

        return [
            'id' => (string) $case->getID(),
            'action_url' => $case->getAdminURL() . '/action',
            'revision' => (int) $case->revision,
            'type' => (string) $case->target_type,
            'title' => $this->title((string) $case->target_type, $who),
            'who' => $who,
            'open' => $case->isOpen(),
            'status' => $case->isOpen() ? $this->translation->translate('Unresolved') : ($outcomes[self::endedAs($case)] ?? $this->translation->translate('Resolved')),
            'outcome' => (string) $case->outcome,
            'outcome_label' => $outcomes[self::endedAs($case)] ?? $this->translation->translate('Resolved'),
            'resolved_by' => (string) $case->resolved_by_name,
            'resolved_at' => (int) $case->resolved_at,
            'first_reported' => (int) $case->first_reported,
            'reasons' => $this->reasonPills($case),
            'snapshot' => [
                'title' => (string) ($snapshot['title'] ?? ''),
                'text' => (string) ($snapshot['text'] ?? ''),
                'time' => (int) ($snapshot['time'] ?? 0),
                'url' => UrlValidator::httpUrl((string) ($snapshot['url'] ?? '')),
                'author_url' => UrlValidator::httpUrl((string) ($snapshot['author_url'] ?? '')),
            ],
            'edited' => $edited,
            'content_removed' => !empty($case->content_removed),
            'content_deleted' => !empty($case->content_deleted),
            'banned_here' => !empty($case->banned_here),
            'is_content' => $case->target_type !== 'profile',
            'reports' => $reports,
            'notes' => $notes,
            'subject' => $subject === null ? null : [
                'url' => $this->addresses->displayUrl() . 'admin/moderation/member/' . $subject->getID(),
                'since' => (int) $subject->created,
                'banned' => $subject->isBanned(),
                'banned_at' => (int) ($subject->getBan()['time'] ?? 0),
                'admin' => !empty($subject->admin),
                'is_self' => (string) $subject->getID() === (string) $admin->getID(),
            ],
            'subject_gone' => $subject === null && (string) $case->subject_uuid !== '',
            'earlier' => count($earlier),
            'earlier_removed' => count(array_filter($earlier, static fn (ModerationCase $other): bool => !empty($other->content_removed) || !empty($other->content_deleted))),
            'log' => $this->logLines($this->records->logEntries(['case_id' => (string) $case->getID()], 200), false),
        ];
    }

    /**
     * The lines of a log.
     *
     * @param list<LogEntry> $entries
     * @return list<array<string, mixed>>
     */
    public function logLines(array $entries, bool $links): array
    {
        $lines = [];
        foreach ($entries as $entry) {
            $caseId = (string) $entry->case_id;
            $lines[] = [
                'time' => (int) $entry->created,
                'action' => (string) $entry->action,
                'actor' => (string) $entry->actor_name,
                'subject' => $links ? (string) $entry->subject_name : '',
                'detail' => $this->logDetail((string) $entry->action, (string) $entry->detail),
                'case_url' => $links && Text::isId($caseId) ? $this->addresses->displayUrl() . 'admin/moderation/case/' . $caseId : '',
            ];
        }

        return $lines;
    }

    /** What a log line adds, in the reader's language: the log keeps a short name (a reason, or what happened); a line written before that is shown as it was stored. */
    private function logDetail(string $action, string $detail): string
    {
        return match (true) {
            $action === 'report' && isset($this->reasons->all()[$detail]) => $this->reasons->label($detail),
            $detail === 'already-gone' => $this->translation->translate('Already gone'),
            $detail === 'posts-hidden' => $this->translation->translate('Posts hidden'),
            preg_match('/^posts-hidden:(\d{1,9})$/', $detail, $count) === 1 => $this->translation->translate('Posts hidden') . ' (' . $count[1] . ')',
            default => $detail,
        };
    }

    /**
     * The row of a banned member.
     *
     * @return array<string, mixed>
     */
    public function banned(User $member): array
    {
        $ban = $member->getBan() ?? ['time' => 0, 'reason' => '', 'by' => ''];
        $by = $ban['by'] !== '' ? Members::find($ban['by']) : null;

        return [
            'url' => $this->addresses->displayUrl() . 'admin/moderation/member/' . $member->getID(),
            'icon' => UrlValidator::httpUrl((string) $member->getIcon()),
            'name' => strip_tags((string) $member->getTitle()),
            'handle' => (string) $member->getHandle(),
            'hidden' => $member->isHiddenByBan(),
            'time' => $ban['time'],
            'by' => $by !== null ? strip_tags((string) $by->getTitle()) : '',
            'reason' => $ban['reason'],
        ];
    }

    /** @return list<array{label: string, urgent: bool, count: int}> */
    private function reasonPills(ModerationCase $case): array
    {
        $pills = [];
        foreach (is_array($case->reasons) ? $case->reasons : [] as $slug => $count) {
            $pills[] = ['label' => $this->reasons->label($slug), 'urgent' => $this->reasons->isUrgent($slug), 'count' => (int) $count];
        }

        return $pills;
    }

    private function title(string $type, string $who): string
    {
        $who = $who !== '' ? $who : $this->translation->translate('someone');

        return match ($type) {
            'comment' => $this->translation->translate('Comment by %s', [$who]),
            'profile' => $this->translation->translate('Profile: %s', [$who]),
            default => $this->translation->translate('Post by %s', [$who]),
        };
    }
}
