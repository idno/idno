<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Entities\User;
use IdnoPlugins\Moderation\Entities\ModerationCase;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Banning a member and lifting the ban, through `User::ban()` and `unban()`, which hold every rule (who may ban whom, the last administrator), and what
 * goes with them: the posts a ban hides, the log and the mail.
 */
#[Autoconfigure(public: true)]
final class Bans
{
    /**
     * Takes the moderation log, the service that hides and restores a member's posts, the mailer of notices to members, and the translator.
     */
    public function __construct(
        private readonly Records $records,
        private readonly Takedowns $takedowns,
        private readonly Notices $notices,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * Bans a member.
     *
     * @param User                                                                      $member  The member to ban
     * @param User                                                                      $admin   The administrator who bans them
     * @param array{reason?: string, hide_all?: bool, notify?: bool, category?: string} $options reason (for administrators), hide_all (hide every post of theirs), notify (mail them), category (a reason's label, named in the mail)
     * @param ModerationCase|null                                                       $case    The moderation case the ban belongs to, for the log
     * @return array{ok: bool, message: string, already?: bool} Whether the member is now banned, the message to show (translated), and `already` when they were banned before
     */
    public function ban(User $member, User $admin, array $options = [], ?ModerationCase $case = null): array
    {
        $found = Members::find((string) $member->getID());
        if ($found === null) {
            return ['ok' => false, 'message' => $this->translation->translate("That member doesn't exist any more.")];
        }
        $member = $found;
        if ($member->isBanned()) {
            if (!empty($options['hide_all'])) {
                // Hiding everything that was asked for with the ban may have stopped part way: asking again does the rest (what is hidden is skipped).
                // No second mail, and the ban is not lifted.
                $member->hideByBan();
                $member->save(true);
                $hidden = $this->takedowns->hideAllBy($member);
                $this->records->log($admin, 'ban', $case, 'posts-hidden:' . $hidden, $member);
            }

            return ['ok' => true, 'message' => $this->translation->translate('That member is already banned.'), 'already' => true];
        }
        $hide = !empty($options['hide_all']);
        if (!$member->ban(Text::clean($options['reason'] ?? '', Text::NOTE_LENGTH), (string) $admin->getID(), $hide)) {
            if ((string) $member->getID() === (string) $admin->getID()) {
                return ['ok' => false, 'message' => $this->translation->translate("You can't ban yourself.")];
            }

            return ['ok' => false, 'message' => $this->translation->translate("The last administrator can't be banned.")];
        }
        $member->save(true);
        // (hiding runs in this request and does not resume if it stops: the log line says how many posts it hid, so a ban that stopped short shows)
        $hidden = $hide ? $this->takedowns->hideAllBy($member) : 0;
        $this->records->log($admin, 'ban', $case, $hide ? 'posts-hidden:' . $hidden : '', $member);
        if (!empty($options['notify']) && !empty($member->email)) {
            $this->notices->deliver('banned', (string) $member->email, ['category' => (string) ($options['category'] ?? '')]);
        }

        return ['ok' => true, 'message' => $this->translation->translate('%s has been banned.', [$member->getTitle()])];
    }

    /**
     * Lifts a member's ban, and puts back the posts the ban hid.
     *
     * @param User                $member The member whose ban is lifted
     * @param User                $admin  The administrator who lifts it
     * @param ModerationCase|null $case   The moderation case the change belongs to, for the log
     * @return array{ok: bool, message: string, already?: bool} Whether the member is not banned now, the message to show (translated), and `already` when they were not banned
     */
    public function lift(User $member, User $admin, ?ModerationCase $case = null): array
    {
        $found = Members::find((string) $member->getID());
        if ($found === null) {
            return ['ok' => false, 'message' => $this->translation->translate("That member doesn't exist any more.")];
        }
        $member = $found;
        if (!$member->isBanned()) {
            return ['ok' => true, 'message' => $this->translation->translate("That member isn't banned."), 'already' => true];
        }
        $member->unban();
        $member->save(true);
        $this->takedowns->unhideAllBy($member);
        $this->records->log($admin, 'unban', $case, '', $member);
        if (!empty($member->email)) {
            $this->notices->deliver('ban-lifted', (string) $member->email);
        }

        return ['ok' => true, 'message' => $this->translation->translate("%s's ban has been lifted.", [$member->getTitle()])];
    }
}
