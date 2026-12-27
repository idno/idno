<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Entities\User;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use IdnoPlugins\Moderation\Entities\Report;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Filing a report as a member. The member a report is about never learns who reported them, and nothing a reporter typed is written to a log.
 */
#[Autoconfigure(public: true)]
final class Reporting
{
    /**
     * Keeps the services a report is filed with: the stored cases and reports, the reportable targets, the reasons, the handling, settings, notices and translation.
     */
    public function __construct(
        private readonly Records $records,
        private readonly Targets $targets,
        private readonly Reasons $reasons,
        private readonly Handling $handling,
        private readonly Settings $settings,
        private readonly Notices $notices,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * Files a report.
     *
     * @return array{ok: bool, message: string, code: int, case: ?ModerationCase, new: bool} 'code' is an HTTP status; 'new' says whether this is the member's first report on the case
     */
    public function file(User $reporter, string $type, string $id, string $comment, string $reason, string $description): array
    {
        $t = $this->translation;
        $refuse = static fn (string $message, int $code = 400): array => ['ok' => false, 'message' => $message, 'code' => $code, 'case' => null, 'new' => false];

        if (!$this->reasons->isValid($reason)) {
            return $refuse($t->translate('Please choose a reason for your report.'));
        }
        $target = $this->targets->resolve($type, $id, $comment);
        if ($target === null) {
            return $refuse($t->translate("We couldn't find what you're reporting. It may have been removed already."), 404);
        }
        $reporterId = (string) $reporter->getID();
        if ($target['subject_id'] !== '' && $target['subject_id'] === $reporterId) {
            return $refuse($t->translate("You can't report yourself or something you posted."));
        }
        $description = Text::description($description);
        $now = time();

        $case = $this->records->openCaseFor($target['key']);
        $report = null;
        if ($case !== null) {
            $existing = $this->records->find(Report::class, ['case_id' => (string) $case->getID(), 'reporter_uuid' => $reporterId], 1);
            $report = $existing[0] ?? null;
        }

        if ($report === null) {
            $recent = 0;
            foreach ($this->records->find(Report::class, ['reporter_uuid' => $reporterId], 200) as $earlier) {
                if ($earlier->created > $now - Text::RATE_WINDOW) {
                    $recent++;
                }
            }
            if ($recent >= Text::RATE_LIMIT) {
                return $refuse($t->translate("You've sent a lot of reports in the last hour. Please try again later."), 429);
            }
        } elseif (is_array($report->entries) && count($report->entries) >= Text::REPEAT_LIMIT) {
            return $refuse($t->translate("You've already reported this. A moderator will review it."), 429);
        }

        if ($case === null) {
            $case = new ModerationCase();
            $case->target_type = $target['type'];
            $case->target_uuid = $target['id'];
            $case->target_local = $target['local'];
            $case->target_key = $target['key'];
            $case->subject_uuid = $target['subject_id'];
            $case->subject_name = $target['subject_name'];
            $case->subject_url = $target['subject_url'];
            $case->snapshot = $target['snapshot'];
            $case->status = ModerationCase::OPEN;
            $case->outcome = '';
            $case->reasons = [];
            $case->urgent = false;
            $case->report_count = 0;
            $case->first_reported = $now;
            $case->notes = [];
            $case->revision = 0;
            $case->reviewed_mailed = [];
        }

        $new = $report === null;
        if ($report === null) {
            $report = new Report();
            $report->reporter_uuid = $reporterId;
            $report->reporter_name = Text::clean($reporter->getTitle(), 200);
            $report->entries = [];
            $case->report_count = (int) $case->report_count + 1;
        }
        $previous = (string) $report->reason;
        $report->reason = $reason;
        $report->description = $description;
        $entries = is_array($report->entries) ? $report->entries : [];
        $entries[] = ['time' => $now, 'reason' => $reason, 'description' => $description];
        $report->entries = $entries;

        // One member counts once, with the reason they gave last
        $reasons = is_array($case->reasons) ? $case->reasons : [];
        if (!$new && isset($reasons[$previous]) && --$reasons[$previous] <= 0) {
            unset($reasons[$previous]);
        }
        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        $case->reasons = $reasons;
        $case->urgent = count(array_filter(array_keys($reasons), fn ($slug): bool => $this->reasons->isUrgent($slug))) > 0;
        $case->last_reported = $now;
        if ($new) {
            $this->records->saveCase($case);
        } else {
            // The same member reporting again is no reason to turn away an administrator who is about to act: the revision stays
            $case->save();
        }

        $report->case_id = (string) $case->getID();
        $report->save();

        if ($new) {
            $this->records->log($reporter, 'report', $case, $reason);
            if (!empty($reporter->email)) {
                $this->notices->deliver('received', (string) $reporter->email, ['case' => $case]);
            }
            if ($this->settings->notifiesAdmins()) {
                foreach ($this->handling->adminsFor($case) as $admin) {
                    if (!empty($admin->email)) {
                        $this->notices->deliver('new-report', (string) $admin->email, [
                            'case' => $case,
                            'reason' => $this->reasons->label($reason),
                            'urgent' => $this->reasons->isUrgent($reason),
                            'description' => $description,
                        ]);
                    }
                }
            }
        }

        return ['ok' => true, 'message' => $t->translate("Thanks. We've got your report."), 'code' => 200, 'case' => $case, 'new' => $new];
    }
}
