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
use Idno\Security\Passwords;

/**
 * What the Users page and the user search ask the site, over the legacy application: the members, the invitations, the kept-back usernames and the list
 * of blocked addresses. Which action a request asks for, what the administrator is told about it and where they go next are the service's.
 *
 * The three methods that invite, send an invitation again and add a member are the legacy page's own, as it had them: entity work with its messages between
 * the steps, each name, address and error escaped where it is added.
 */
final class LegacyMembers implements Members
{
    private const CLASSES = ["Idno\\Entities\\User", "Idno\\Entities\\RemoteUser"];

    /** The pattern an email address is found by in the text typed to block or unblock addresses. */
    private const ADDRESS = '/[a-z\d._%+-]+@[a-z\d.-]+\.[a-z]{2,4}\b/i';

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

    public function currentMemberUuid(): string
    {
        return (string) Idno::site()->session()->currentUserUUID();
    }

    public function grantAdmin(string $uuid): ?string
    {
        if (($user = User::getByUUID($uuid)) instanceof User) {
            $user->setAdmin(true);
            $user->save();

            return (string) $user->getTitle();
        }

        return null;
    }

    public function revokeAdmin(string $uuid, string $byUuid): ?string
    {
        if (($user = User::getByUUID($uuid)) instanceof User && $this->mayDemoteOrDelete($user, $byUuid)) {
            $user->setAdmin(false);
            $user->save();

            return (string) $user->getTitle();
        }

        return null;
    }

    public function delete(string $uuid, string $byUuid): ?string
    {
        if (($user = User::getByUUID($uuid)) instanceof User && $this->mayDemoteOrDelete($user, $byUuid)) {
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
    private function mayDemoteOrDelete(User $user, string $byUuid): bool
    {
        $why = $user->whyNotRemovableBy($byUuid);
        if ($why === '') {
            return true;
        }
        $user->explainWhyNotRemovable($why);

        return false;
    }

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
            $invitation->invited_by    = $inviter->getUUID();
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

    public function addUser(array $fields): void
    {
        $site = Idno::site();
        if (!$site->config()->canAddUsers()) {
            $site->session()->addMessage($site->language()->_("You can't add any more users to your site."));

            return;
        }

        $name      = $fields['name'];
        $handle    = trim($fields['handle']);
        $email     = trim($fields['email']);
        $password  = trim($fields['password1']);
        $password2 = trim($fields['password2']);

        $user = new User();

        if (empty($password) || $password != $password2 || strlen($password) > Passwords::MAX_BYTES) {
            $site->session()->addMessage($site->language()->_("Please make sure your passwords match and aren't empty."));
        } else if (empty($handle) && empty($email)) {
            $site->session()->addMessage($site->language()->_("Please enter a username and email address."));
        } else if (!empty($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            if (!($emailuser = User::getByEmail($email))
            && !($handleuser = User::getByHandle($handle) ?: AccountRegistry::handleIsReserved($handle))
            && !empty($handle) && strlen($handle) <= 32
            && !substr_count($handle, '/')
            ) {
                $user         = new User();
                $user->email  = $email;
                $user->handle = strtolower(trim($handle)); // Trim the handle and set it to lowercase
                $user->setPassword($password);
                if (empty($name)) {
                    $name = $user->handle;
                }
                $user->setTitle($name);
                $user->save();
            } else {
                if (empty($handle)) {
                    $site->session()->addMessage($site->language()->_("Please create a username."));
                }
                if (strlen($handle) > 32) {
                    $site->session()->addMessage($site->language()->_("Your username is too long."));
                }
                if (substr_count($handle, '/')) {
                    $site->session()->addMessage($site->language()->_("Usernames can't contain a slash %s character.", ["('/')"]));
                }
                if (!empty($handleuser)) {
                    $site->session()->addMessage($site->language()->_("Unfortunately, someone is already using that username. Please choose another."));
                }
                if (!empty($emailuser)) {
                    $site->session()->addMessage($site->language()->_("Hey, it looks like there's already an account with that email address. Did you forget your login?"));
                }
            }
        } else {
            $site->session()->addMessage($site->language()->_("That doesn't seem like it's a valid email address."));
        }

        if (!empty($user->_id)) {
            $site->session()->addMessage($site->language()->esc_("User %s was created. You may wish to email them to let them know.", [$user->getHandle()]));
        } else {
            $site->session()->addMessageAtStart("We couldn't register that user.");
        }
    }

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

    public function search(string $query, int $limit, int $offset, string $sort, string $order, string $template): array
    {
        // The rows are drawn on a template of the default type, but the `action_link()` in a row draws its link through `Actions::createLink()`, which uses
        // a copy of the SITE's template, and that one is on the JSON type: its `forms/link` is the copy in `templates/classic/`, which keeps each link's
        // form in a global when the request is an XHR one (the search's script sends X-Requested-With). So the forms of the links come here, and nothing
        // else can fill the global on this page (`UserSearchActionLinksTest` fails without this read).
        Idno::site()->template()->setTemplateType('json');

        $search = [];
        if (!empty($query)) {
            if (filter_var($query, FILTER_VALIDATE_EMAIL)) {
                $search['email'] = $query;  // Fudge email search within the limits of what we can do right now
            } else {
                $search = Idno::site()->db()->createSearchArray($query);
            }
        }

        $users = User::getFromX(self::CLASSES, $search, [], $limit, $offset);
        $count = User::countFromX(self::CLASSES, $search);

        $results = ['count' => $count, 'rendered' => ''];

        $t = new DefaultTemplate();
        if (!empty($users)) {
            foreach ($users as $user) {
                $results['rendered'] .= $t->__(['user' => $user])->draw($template);
            }
        }

        global $template_postponed_link_actions;
        if (!empty($template_postponed_link_actions)) {
            $results['rendered'] .= $template_postponed_link_actions;
        }

        return $results;
    }
}
