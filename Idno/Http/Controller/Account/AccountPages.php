<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Account;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Security\LoginAttempts;
use Idno\Security\LoginThrottle;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\Response;

/**
 * The member's own account pages. The one implementation `AccountController` calls; each asks for a signed-in member the site lets write before it runs, and
 * a POST for the session's form token, so nothing here checks who is asking.
 *
 * The settings (`settings()`, `saveSettings()`):
 * - changing the email address or the password takes the member's CURRENT password, so a stolen session alone cannot take the account over. It is counted
 *   as a sign-in for the account is (the same count: a guess here is a guess at the sign-in page), is asked before anything else is looked at, and when it
 *   is wrong, or the account is locked for too many wrong ones, NOTHING is changed, the name too;
 * - otherwise what is not empty is stored: the name, a handle that differs, an address that differs, is valid and is nobody else's, a password the site
 *   accepts; the time zone is stored as it was sent;
 * - what was refused is said, and "Your details were saved." ends the messages; the browser goes back to where it came from.
 * No password, current or new, is a variable of any page, a message or a log line. Every field is read as text: a field sent as an array is empty.
 */
final class AccountPages
{
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly MemberSettings $settings,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly LoginAttempts $attempts,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /** The settings form. */
    public function settings(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Account settings'),
            'body' => $this->renderer->template('account/settings', []),
        ]);
    }

    /** Saves the settings form and goes back to where the browser came from. */
    public function saveSettings(PageContext $page): Response
    {
        $member = $this->settings->currentMember();
        $name = $page->text('name');
        $email = $page->text('email');
        $password = trim($page->text('password'));
        $handle = trim($page->text('handle'));
        $timezone = trim($page->text('timezone'));
        $back = fn (): Response => $this->renderer->redirect($page, $this->addresses->back($page));

        // the member's own address in other letters is the same address: no change, no password asked, and not "taken"
        $changesEmail = self::filled($email) && mb_strtolower($email) !== mb_strtolower($this->settings->emailOf($member));
        if ($changesEmail || self::filled($password)) {
            $key = LoginThrottle::keyForAccount($this->settings->accountId($member));
            if (!$this->attempts->attempt($key)) {
                $this->messages->addError($this->translation->translate('Too many failed sign-in attempts for that username or email address. Please wait a few minutes and try again.'));

                return $back();
            }
            if (!$this->settings->checkPassword($member, trim($page->text('current_password')))) {
                $this->messages->addError($this->translation->translate("Your current password isn't right, so nothing was changed. Please enter it to change your email address or password."));

                return $back();
            }
            $this->attempts->reset($key);
        }

        $newName = self::filled($name) ? $name : '';
        $newHandle = self::filled($handle) && $handle != $this->settings->handleOf($member) ? $handle : '';

        $newEmail = '';
        if ($changesEmail && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            if (!$this->settings->emailTaken($email)) {
                $newEmail = $email;
            } else {
                // a message is markup: the address is what the member typed
                $this->messages->addError(htmlentities($this->translation->translate('Someone is already using %s as their email address.', [$email]), ENT_QUOTES, 'UTF-8'));
            }
        }

        $newPassword = '';
        if (self::filled($password)) {
            if ($this->settings->passwordIsStrong($password)) {
                $this->messages->add($this->translation->translate('Your password has been updated.'));
                $newPassword = $password;
            } else {
                $this->messages->addError($this->translation->translate('Sorry, your password is too weak'));
            }
        }

        $this->settings->apply($member, $newName, $newHandle, $newEmail, $newPassword, $timezone);
        if ($this->settings->save($member)) {
            $this->messages->add($this->translation->translate('Your details were saved.'));
        }

        return $back();
    }

    /** What PHP's `empty()` leaves: a value that is not '' and not '0', as the form's fields were always read. */
    private static function filled(string $value): bool
    {
        return $value !== '' && $value !== '0';
    }
}
