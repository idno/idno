<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\AccountRegistry;
use Idno\Core\DefaultTemplate;
use Idno\Core\Email;
use Idno\Core\Idno;
use Idno\Entities\Invitation;
use Idno\Entities\ReservedHandle;
use Idno\Entities\User;
use Idno\Http\Controller\Admin\Members;

/**
 * Adapts the administrator's Users page and the user search to the legacy application: the members, the invitations, the kept-back usernames and the
 * list of blocked addresses. Which action a request asks for, what the administrator is told about it and where they go next are the service's.
 *
 * `invite()` and `resendInvitation()` are the exceptions: they do their own entity work and add the messages the administrator sees between the
 * steps, with each name, address and error escaped where it is added.
 */
final class LegacyMembers implements Members
{
    private const CLASSES = ["Idno\\Entities\\User", "Idno\\Entities\\RemoteUser"];

    /** The pattern an email address is found by in the text typed to block or unblock addresses. */
    private const ADDRESS = '/[a-z\d._%+-]+@[a-z\d.-]+\.[a-z]{2,4}\b/i';

    /**
     * One page of the Users page: the members (local and remote) with the total, every pending invitation, the kept-back usernames with their own paging, and the settings the invite form needs.
     */
    public function listing(int $limit, int $offset, int $reservedOffset): array
    {
        $users = User::getFromX(self::CLASSES, [], [], $limit, $offset);
        $count = User::countFromX(self::CLASSES);

        $invitations = Invitation::all();
        $reserved = array_map(static fn ($r) => ['handle' => (string) $r->display, 'at' => (int) $r->created], ReservedHandle::page(self::RESERVED_PER_PAGE, $reservedOffset));

        return [
            'items' => $users,
            'invitations' => $invitations,
            'mail_configured' => Email::isConfigured(),
            'invitation_days' => Invitation::lifetimeDays(),
            'invitation_batch' => Invitation::MAX_PER_BATCH,
            'count' => $count,
            'items_per_page' => $limit,
            'reserved_handles' => $reserved,
            'reserved_total' => ReservedHandle::total(),
            'reserved_offset' => $reservedOffset,
            'reserved_per_page' => self::RESERVED_PER_PAGE,
        ];
    }

    /**
     * The member a request names, by the record id and by nothing else: a public id (an address) finds nobody, so a form can never name a member
     * by a value that is not theirs alone. Only a member is found: the id of a post or a file names none.
     */
    private function member(string $id): ?User
    {
        $found = $id === '' ? false : User::getByID($id);

        return $found instanceof User ? $found : null;
    }

    /**
     * Makes the member an administrator and saves them. Returns their name, or null when the id names no member.
     */
    public function grantAdmin(string $id): ?string
    {
        if (($user = $this->member($id)) instanceof User) {
            $user->setAdmin(true);
            $user->save();

            return (string) $user->getTitle();
        }

        return null;
    }

    /**
     * Takes administrator rights from the member and saves them. Returns their name, or null when the id names no member or the change is refused (the administrator's own rights, or the last administrator's). A refusal is explained in the session messages.
     */
    public function revokeAdmin(string $id, string $byId): ?string
    {
        if (($user = $this->member($id)) instanceof User && $this->mayDemoteOrDelete($user, $byId)) {
            $user->setAdmin(false);
            $user->save();

            return (string) $user->getTitle();
        }

        return null;
    }

    /**
     * Deletes the member's account. Returns their name, or null when the id names no member, the deletion is refused (see revokeAdmin()), or it fails.
     */
    public function delete(string $id, string $byId): ?string
    {
        if (($user = $this->member($id)) instanceof User && $this->mayDemoteOrDelete($user, $byId)) {
            if ($user->delete()) {
                return (string) $user->getTitle();
            }
        }

        return null;
    }

    /**
     * Whether the administrator who asks may take this member's rights away or delete the account: not their own, and not those of the last administrator.
     * The page does not offer either for oneself, but a request can still ask. Says why when the answer is no.
     */
    private function mayDemoteOrDelete(User $user, string $byId): bool
    {
        $why = $user->whyNotRemovableBy($byId);
        if ($why === '') {
            return true;
        }
        $user->explainWhyNotRemovable($why);

        return false;
    }

    /**
     * Frees a kept-back username so that someone can register it. False when it was not held.
     */
    public function releaseHandle(string $handle): bool
    {
        return (bool) AccountRegistry::releaseHandle($handle);
    }

    /** The invitation an id names, and only an invitation: an id of anything else (a post) is none. */
    private function invitation(string $id): ?Invitation
    {
        $found = Invitation::unrestricted(static fn () => Invitation::getByID($id));

        return $found instanceof Invitation ? $found : null;
    }

    /**
     * Deletes the invitation, so its link stops working. Returns the invited address, or null when the id names no invitation or it cannot be deleted.
     */
    public function withdrawInvitation(string $id): ?string
    {
        $invitation = $this->invitation($id);
        if ($invitation && $invitation->delete()) {
            return (string) $invitation->email;
        }

        return null;
    }

    /**
     * Send an invitation again: the same invitation, with its role, its time starting again (and a new code if the old one had expired). The address is
     * checked as the invite form checks it: an address that has been blocked since, or that has an account now, gets nothing.
     */
    public function resendInvitation(string $id): void
    {
        $invitation = $this->invitation($id);
        if (!$invitation) {
            return;
        }
        $site  = Idno::site();
        $lang  = $site->language();
        $email = (string) $invitation->email;
        if ($site->config()->emailIsBlocked($email)) {
            $site->session()->addErrorMessage($lang->esc_("%s is blocked from this site, so the invitation was not sent.", [$email]));

            return;
        }
        if (User::getByEmail($email)) {
            $site->session()->addErrorMessage($lang->esc_("%s is already a member, so the invitation was not sent.", [$email]));

            return;
        }
        // As the invite form: a link to a site that cannot take another member would only be refused
        if (!$site->config()->canAddUsers()) {
            $site->session()->addErrorMessage($lang->_("You can't add any more users to your site."));

            return;
        }
        $invitation->renew();
        $invitation->save();
        if ($invitation->send()) {
            $site->session()->addMessage($lang->esc_("The invitation was sent to %s again.", [$email]));
        } else {
            $site->session()->addErrorMessage($lang->esc_("The invitation for %s is still good, but the email was not sent. %s You can copy its link from the list below and send it yourself.", [$email, $invitation->sendError]));
        }
    }

    /**
     * Invite the addresses typed into the invite form, as members or as administrators. An invitation is made and kept even when its email cannot be
     * sent: the administrator is told why, and can copy the link from the list. Whether it makes an administrator is the stored role, which only this
     * form sets, and asking for it needs the box that says what administrators can do ticked.
     */
    public function invite(string $addresses, string $role, bool $confirmed): void
    {
        $site    = Idno::site();
        $lang    = $site->language();
        $session = $site->session();
        $inviter = $session->currentUser();

        $role = $role === Invitation::ROLE_ADMIN ? Invitation::ROLE_ADMIN : Invitation::ROLE_MEMBER;
        if ($role === Invitation::ROLE_ADMIN && !$confirmed) {
            $session->addErrorMessage($lang->_("Nobody was invited. To invite someone as an administrator, tick the box that says you understand what administrators can do."));

            return;
        }

        list($addresses, $invalid) = Invitation::parseAddresses($addresses);
        if ($invalid) {
            $session->addErrorMessage($lang->esc_("These don't look like email addresses and were skipped: %s", [implode(', ', $invalid)]));
        }
        if (!$addresses) {
            $session->addErrorMessage($lang->_("No email addresses were found. Enter one or more addresses, separated by commas or new lines."));

            return;
        }
        if (count($addresses) > Invitation::MAX_PER_BATCH) {
            $session->addErrorMessage($lang->esc_("Nobody was invited: that is %d addresses, and at most %d can be invited at once.", [count($addresses), Invitation::MAX_PER_BATCH]));

            return;
        }
        if (!$site->config()->canAddUsers()) {
            $session->addErrorMessage($lang->_("You can't add any more users to your site."));

            return;
        }

        $sent    = [];
        $unsent  = [];
        $members = [];
        $blocked = [];
        $reason  = '';
        foreach ($addresses as $email) {
            if ($site->config()->emailIsBlocked($email)) {
                $blocked[] = $email;
                continue;
            }
            if (User::getByEmail($email)) {
                $members[] = $email;
                continue;
            }
            // One invitation per address: inviting again renews the one there is, with the role asked for now
            $invitation = Invitation::getByEmail($email);
            if (!$invitation) {
                $invitation = new Invitation();
                if (!$invitation->associateWithEmail($email)) {
                    continue;
                }
            }
            $invitation->renew();
            $invitation->setRole($role);
            $invitation->inviter_name  = $inviter->getTitle();
            $invitation->invited_by    = $inviter->getID(); // (the member's record id)
            $invitation->inviter_email = (string) $inviter->email;
            $invitation->save();
            if ($invitation->send()) {
                $sent[] = $email;
            } else {
                $unsent[] = $email;
                $reason   = $invitation->sendError;
            }
        }

        if ($sent) {
            if ($role === Invitation::ROLE_ADMIN) {
                $session->addMessage($lang->esc_("Invited as administrators: %s", [implode(', ', $sent)]));
            } else {
                $session->addMessage($lang->esc_("Invited: %s", [implode(', ', $sent)]));
            }
        }
        if ($unsent) {
            $session->addErrorMessage($lang->esc_("Invitations were made for %s, but the email was not sent. %s You can copy each invitation's link from the list below and send it yourself.", [implode(', ', $unsent), $reason]));
        }
        if ($members) {
            $session->addMessage($lang->esc_("Already members, so not invited: %s", [implode(', ', $members)]));
        }
        if ($blocked) {
            $session->addErrorMessage($lang->esc_("These addresses are blocked from this site, so they were not invited: %s", [implode(', ', $blocked)]));
        }
    }

    /**
     * Blocks every email address found in the text and saves the settings. Returns how many were newly blocked.
     */
    public function blockEmails(string $text): int
    {
        preg_match_all(self::ADDRESS, $text, $matches);

        $count = 0;
        if (!empty($matches[0])) {
            foreach ($matches[0] as $email) {
                if (Idno::site()->config()->addBlockedEmail($email)) {
                    $count++;
                }
            }
            Idno::site()->config()->save();
        }

        return $count;
    }

    /**
     * Unblocks every email address found in the text and saves the settings. Returns how many were blocked before.
     */
    public function unblockEmails(string $text): int
    {
        preg_match_all(self::ADDRESS, $text, $matches);

        $count = 0;
        if (!empty($matches[0])) {
            foreach ($matches[0] as $email) {
                if (Idno::site()->config()->removeBlockedEmail($email)) {
                    $count++;
                }
            }
            Idno::site()->config()->save();
        }

        return $count;
    }

    /** How many matches a search by name looks at to put them in order (the store keeps members newest first and has no ordering by name). */
    private const NAME_SORT_MAX = 10000;

    /**
     * One page of the members that match, in the order asked for. The store lists them newest first, so that order and its mirror (oldest first, the
     * page counted from the other end) are read directly; by name the matches are sorted here, which loads (and so can page, and reports a count of) no more than NAME_SORT_MAX of them: a lot of memory
     * for an administrator's own request on a large site.
     *
     * @param array<string, mixed> $search the store's search conditions the members must meet
     * @param int $count how many members match the search, which the page counted from the other end needs
     *
     * @return array<int, User> the members of the page, in the order asked for
     */
    private function page(array $search, int $count, int $limit, int $offset, string $sort, string $order): array
    {
        if ($sort === 'created' && $order === 'desc') {
            return User::getFromX(self::CLASSES, $search, [], $limit, $offset);
        }
        if ($sort === 'created') {
            $start = max(0, $count - $offset - $limit);
            $take = $count - $offset - $start;

            return $take > 0 ? array_reverse(array_values(User::getFromX(self::CLASSES, $search, [], $take, $start))) : [];
        }
        $all = array_values(User::getFromX(self::CLASSES, $search, [], self::NAME_SORT_MAX, 0));
        usort($all, static fn (User $a, User $b): int => strnatcasecmp((string) $a->getTitle(), (string) $b->getTitle()));
        if ($order === 'desc') {
            $all = array_reverse($all);
        }

        return array_slice($all, $offset, $limit);
    }

    /** How many members are read at a time when a search looks for a part of a name, username or address. */
    private const SCAN_CHUNK = 500;

    /**
     * The members a search finds, newest first: those the store's text search finds (name, username, profile text) and those whose name, username or
     * email address holds the text, in any letter case. At most NAME_SORT_MAX members are looked at, as for the sort by name.
     *
     * @return array<int, User> the members that match the text, newest first
     */
    private function matching(string $query): array
    {
        $needle = mb_strtolower($query);
        $found = [];
        foreach (User::getFromX(self::CLASSES, Idno::site()->db()->createSearchArray($query), [], self::NAME_SORT_MAX, 0) as $user) {
            $found[(string) $user->getID()] = true;
        }

        $matches = [];
        for ($start = 0; $start < self::NAME_SORT_MAX; $start += self::SCAN_CHUNK) {
            $chunk = array_values(User::getFromX(self::CLASSES, [], [], self::SCAN_CHUNK, $start));
            foreach ($chunk as $user) {
                $hit = isset($found[(string) $user->getID()]);
                foreach ([$user->email ?? null, $user->handle ?? null, $user->getTitle()] as $text) {
                    if (!$hit && is_string($text) && str_contains(mb_strtolower($text), $needle)) {
                        $hit = true;
                    }
                }
                if ($hit) {
                    $matches[] = $user;
                }
            }
            if (count($chunk) < self::SCAN_CHUNK) {
                break;
            }
        }

        return $matches;
    }

    /**
     * One page of matches already in memory (newest first), in the order asked for.
     *
     * @param array<int, User> $matches the members that matched, newest first
     *
     * @return array<int, User> the members of the page, in the order asked for
     */
    private function pageOf(array $matches, int $limit, int $offset, string $sort, string $order): array
    {
        if ($sort === 'name') {
            usort($matches, static fn (User $a, User $b): int => strnatcasecmp((string) $a->getTitle(), (string) $b->getTitle()));
        }
        if (($sort === 'name' ? $order === 'desc' : $order === 'asc')) {
            $matches = array_reverse($matches);
        }

        return array_slice($matches, $offset, $limit);
    }

    /**
     * One page of members for the user search, drawn as rows with the given template: the total as `count` and the markup as `rendered`. A search finds members
     * whose name, username or email address holds the text in any letter case, and the sort is by name or by the date they joined.
     */
    public function search(string $query, int $limit, int $offset, string $sort, string $order, string $template): array
    {
        // A row's `action_link()` draws its link through `Actions::createLink()`, on a copy of the SITE's template: that one is put on the default type
        // while the rows are drawn, so each link is the built-in look's, which prints its form after it when the request is an XHR one (the search's
        // script sends X-Requested-With; `UserSearchActionLinksTest`).
        $site = Idno::site()->template();
        $type = $site->getTemplateType();
        $site->setTemplateType('default');

        if ($query !== '') {
            // The store's indexes hold a whole name, username or address, so a part of one is found here
            $matches = $this->matching($query);
            $count = count($matches);
            $users = $this->pageOf($matches, $limit, $offset, $sort, $order);
        } else {
            $count = User::countFromX(self::CLASSES, []);
            $users = $this->page([], $count, $limit, $offset, $sort, $order);
        }

        // by name only the first NAME_SORT_MAX matches can be paged, so that is the count the pages can show
        $results = ['count' => $sort === 'name' ? min($count, self::NAME_SORT_MAX) : $count, 'rendered' => ''];

        $t = new DefaultTemplate();
        // A row draws the extension point plugins add actions to (forms/components/usersearch/user/actions): it reads the site's registrations
        $t->useSlots(Idno::container()->get(\Idno\Templating\SlotRegistry::class));
        try {
            foreach ($users ?: [] as $user) {
                $results['rendered'] .= $t->__(['user' => $user])->draw($template);
            }
        } finally {
            $site->setTemplateType($type);
        }

        return $results;
    }
}
