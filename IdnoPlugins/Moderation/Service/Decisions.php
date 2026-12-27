<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * What an administrator does with a case: dismiss it, remove what it is about, ban the member, reopen, restore, delete for good, lift a ban, add a note.
 * Each goes through the core methods (`Takedowns`, `Bans`) and is written to the log.
 *
 * The caller has checked that the person is an administrator; this checks again that the administrator may handle this case, and that the case is as the
 * administrator saw it (an action names the revision it saw).
 */
#[Autoconfigure(public: true)]
final class Decisions
{
    /**
     * Takes the services an administrator's action on a case uses.
     */
    public function __construct(
        private readonly Records $records,
        private readonly Handling $handling,
        private readonly Targets $targets,
        private readonly Takedowns $takedowns,
        private readonly Bans $bans,
        private readonly Notices $notices,
        private readonly Reasons $reasons,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * Acts on a case as an administrator.
     *
     * @param string $action  'dismiss', 'remove', 'ban', 'reopen', 'restore', 'delete', 'unban' or 'note'
     * @param array{revision?: mixed, reason?: string, remove_content?: bool, hide_all?: bool, notify?: bool, text?: string} $options 'revision' (the case's revision the administrator saw), and for 'ban': reason, remove_content, hide_all, notify; for 'note': text
     * @return array{ok: bool, message: string, code: int} whether the action was done, the message to show the administrator (what was done, or why it was refused), and the HTTP status (200, or a refusal's: 400, 403, 404 or 409)
     */
    public function act(ModerationCase $case, User $admin, string $action, array $options = []): array
    {
        $t = $this->translation;
        $refuse = static fn (string $message, int $code = 409): array => ['ok' => false, 'message' => $message, 'code' => $code];
        $done = static fn (string $message): array => ['ok' => true, 'message' => $message, 'code' => 200];

        // The administrator is checked first, before anything is read or changed
        if (empty($admin->admin) || $admin->isBanned() || $admin->isClosed()) {
            return $refuse($t->translate("You can't act on a report."), 403);
        }
        // Work on the case as it is stored now: another administrator may have acted
        $case = $this->records->load((string) $case->getID());
        if ($case === null) {
            return $refuse($t->translate("That report doesn't exist any more."), 404);
        }
        if (!$this->handling->canHandle($admin, $case)) {
            return $refuse($t->translate("You can't act on a report about yourself."), 403);
        }

        if ($action === 'note') {
            $text = Text::clean($options['text'] ?? '', Text::NOTE_LENGTH);
            if ($text === '') {
                return $refuse($t->translate('Please write a note first.'), 400);
            }
            $notes = is_array($case->notes) ? $case->notes : [];
            $notes[] = ['time' => time(), 'by' => (string) $admin->getID(), 'by_name' => Text::clean($admin->getTitle(), 200), 'text' => $text];
            $case->notes = $notes;
            // A note changes nothing an action depends on, so the revision stays
            $this->records->saveNote($case);
            $this->records->log($admin, 'note', $case);

            return $done($t->translate('Your note was added.'));
        }

        if ((int) ($options['revision'] ?? -1) !== (int) $case->revision) {
            return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
        }

        $entity = $this->records->targetEntityOf($case);

        switch ($action) {
            case 'dismiss':
                if (!$case->isOpen()) {
                    return $refuse($t->translate('This report is already resolved.'));
                }
                if (!$this->resolve($case, $admin, 'dismissed')) {
                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }
                $this->records->log($admin, 'dismiss', $case);
                $this->tellReporters($case, false);

                return $done($t->translate('The report was dismissed.'));

            case 'remove':
                if (!$case->isOpen()) {
                    return $refuse($t->translate('This report is already resolved.'));
                }
                if ($case->target_type === 'profile') {
                    return $refuse($t->translate("A profile can't be removed. You can ban the member instead."), 400);
                }
                $removed = $this->removeContent($case, $entity);
                if (!$this->resolve($case, $admin, 'removed')) {
                    // The content is put back: the other administrator's decision stands, and this one was not recorded
                    if ($removed) {
                        $this->restoreContent($case, $entity);
                    }

                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }
                $this->records->log($admin, 'remove', $case, $removed ? '' : 'already-gone');
                $this->tellReporters($case, true);
                if ($removed) {
                    $this->tellSubject($case, 'content-removed');
                }

                return $done($removed ? $t->translate('The content was removed.') : $t->translate('The content was already gone. The report is resolved.'));

            case 'ban':
                if (!$case->isOpen()) {
                    return $refuse($t->translate('This report is already resolved.'));
                }
                $subject = $this->records->subjectOf($case);
                if ($subject === null) {
                    return $refuse($t->translate('There is no member of this site to ban here.'), 400);
                }
                // The post goes first: once the member is banned nothing is sent to other servers in their name, and the removal has to reach them
                $removedHere = false;
                if (!empty($options['remove_content']) && $case->target_type !== 'profile' && ($subject->isBanned() || $subject->canBeBannedBy((string) $admin->getID()))) {
                    $removedHere = $this->removeContent($case, $entity);
                }
                $result = $this->bans->ban($subject, $admin, [
                    'reason' => $options['reason'] ?? '',
                    'hide_all' => !empty($options['hide_all']),
                    'notify' => !empty($options['notify']),
                    'category' => $this->reasons->label($this->reasons->main($case)),
                ], $case);
                if (!$result['ok']) {
                    if ($removedHere) {
                        // The post is down already: the case and the log say so, and the administrator is told the ban failed
                        $this->records->saveCase($case);
                        $this->records->log($admin, 'remove', $case);
                    }

                    return $refuse($result['message'], 400);
                }
                $case->banned_here = empty($result['already']);
                $case->hid_all = !empty($options['hide_all']) && empty($result['already']);
                if ($removedHere) {
                    $this->records->log($admin, 'remove', $case);
                    $this->tellSubject($case, 'content-removed');
                }
                if (!$this->resolve($case, $admin, 'banned')) {
                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }
                $this->tellReporters($case, true);

                return $done($result['message']);

            case 'reopen':
                if ($case->isOpen() || $case->outcome !== 'dismissed') {
                    return $refuse($t->translate('Only a dismissed report can be reopened.'));
                }
                if ($this->records->openCaseFor((string) $case->target_key) !== null) {
                    return $refuse($t->translate('There is a newer open report about the same thing. Handle that one instead.'));
                }
                $case->status = ModerationCase::OPEN;
                $case->outcome = '';
                $case->resolved_at = 0;
                $case->resolved_by = '';
                if (!$this->records->saveDecision($case)) {
                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }
                $this->records->log($admin, 'reopen', $case);

                return $done($t->translate('The report is back in the unresolved queue.'));

            case 'restore':
                if ($case->isOpen() || empty($case->content_removed) || !empty($case->content_deleted)) {
                    return $refuse($t->translate('There is nothing to restore here.'));
                }
                if (!$this->restoreContent($case, $entity)) {
                    return $refuse($t->translate("The content couldn't be restored: its post no longer exists."));
                }
                $case->content_removed = false;
                if ($case->outcome === 'removed') {
                    $case->outcome = 'restored';
                }
                if (!$this->records->saveDecision($case)) {
                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }
                $this->records->log($admin, 'restore', $case);
                $this->tellSubject($case, 'restored');

                return $done($t->translate('The content was restored.'));

            case 'delete':
                if ($case->isOpen() || empty($case->content_removed) || !empty($case->content_deleted)) {
                    return $refuse($t->translate('There is nothing to delete here.'));
                }
                if ($case->target_type === 'post' && $entity !== null && $entity->delete() === false) {
                    return $refuse($t->translate("The post couldn't be deleted."));
                }
                $case->kept_comment = null;
                $case->content_deleted = true;
                if (!$this->records->saveDecision($case)) {
                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }
                $this->records->log($admin, 'delete', $case);

                return $done($t->translate('The content was deleted permanently.'));

            case 'unban':
                $subject = $this->records->subjectOf($case);
                if ($case->isOpen() || $subject === null || !$subject->isBanned()) {
                    return $refuse($t->translate('There is no ban to lift here.'));
                }
                $result = $this->bans->lift($subject, $admin, $case);
                if ($case->outcome === 'banned') {
                    $case->outcome = 'ban_lifted';
                }
                if (!$this->records->saveDecision($case)) {
                    return $refuse($t->translate('Another moderator has already handled this report, or it has changed. Have another look before you act.'));
                }

                return $done($result['message']);
        }

        return $refuse($t->translate("That isn't something you can do with a report."), 400);
    }

    /** Records the outcome; false when the case was decided by someone else meanwhile (nothing is written) */
    private function resolve(ModerationCase $case, User $admin, string $outcome): bool
    {
        $case->status = ModerationCase::RESOLVED;
        $case->outcome = $outcome;
        $case->resolved_at = time();
        $case->resolved_by = (string) $admin->getID();
        $case->resolved_by_name = Text::clean($admin->getTitle(), 200);

        return $this->records->saveDecision($case);
    }

    /** Takes down what a case is about. False if it is no longer there. */
    private function removeContent(ModerationCase $case, ?Entity $entity): bool
    {
        if ($entity === null) {
            return false;
        }
        if ($case->target_type === 'post') {
            if (!$this->targets->isPost($entity) || !$this->takedowns->takedown($entity)) {
                return false;
            }
            $case->content_removed = true;

            return true;
        }
        if ($case->target_type === 'comment') {
            $local = (string) $case->target_local;
            $annotation = $entity->getAnnotation($local);
            if (!is_array($annotation)) {
                return false;
            }
            $subtype = $entity->getAnnotationSubtype($local);
            // The key the comment is stored under (its id, or the address an upgraded comment keeps): a restore puts it back under that key
            $key = $entity->annotationKeyFor($local);
            if ($key === null || !$entity->removeAnnotation($local) || !$entity->saveAnnotations()) {
                return false;
            }
            $case->kept_comment = ['subtype' => $subtype ?: 'reply', 'local' => $key, 'annotation' => $annotation];
            $case->content_removed = true;

            return true;
        }

        return false;
    }

    /**
     * Puts back what the case took away: the post, or the comment it kept. False when there is nothing to put back or it could not be put back.
     */
    private function restoreContent(ModerationCase $case, ?Entity $entity): bool
    {
        if ($entity === null) {
            return false;
        }
        if ($case->target_type === 'post') {
            return $this->takedowns->restore($entity);
        }
        $kept = $case->kept_comment;
        if (!is_array($kept) || empty($kept['annotation']) || !is_string($kept['local'] ?? null) || !is_string($kept['subtype'] ?? null)) {
            return false;
        }
        if (!$entity->restoreAnnotation($kept['subtype'], $kept['local'], (array) $kept['annotation']) || !$entity->saveAnnotations()) {
            return false;
        }
        $case->kept_comment = null;

        return true;
    }

    /**
     * Tells each reporter on a case that it has been reviewed: once, and again only if the answer changes after a report was reopened. They are told
     * whether something was done, not what, and not by whom.
     */
    private function tellReporters(ModerationCase $case, bool $actionTaken): void
    {
        // sha1(the reporter's record id) => what they were last told: 'action' or 'none'
        $told = is_array($case->reviewed_mailed) ? $case->reviewed_mailed : [];
        $outcome = $actionTaken ? 'action' : 'none';
        foreach ($this->records->reportsOf($case) as $report) {
            $key = sha1((string) $report->reporter_uuid);
            if (($told[$key] ?? '') === $outcome) {
                continue;
            }
            $told[$key] = $outcome;
            $reporter = $this->records->reporterOf($report);
            if ($reporter !== null && !empty($reporter->email)) {
                $this->notices->deliver('reviewed', (string) $reporter->email, ['case' => $case, 'action_taken' => $actionTaken]);
            }
        }
        $case->reviewed_mailed = $told;
        $case->save();
    }

    /** Tells the member a case is about what happened to their content. They are told the reason, never who reported them or which administrator acted. */
    private function tellSubject(ModerationCase $case, string $kind): void
    {
        $subject = $this->records->subjectOf($case);
        if ($subject !== null && !empty($subject->email)) {
            $this->notices->deliver($kind, (string) $subject->email, ['case' => $case, 'category' => $this->reasons->label($this->reasons->main($case))]);
        }
    }
}
