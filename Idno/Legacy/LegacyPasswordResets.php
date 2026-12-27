<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Email;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Account\PasswordResets;

/**
 * Adapts the password-reset pages to the legacy session, user entities and mailer: it finds the account a reset was asked for, issues and mails the
 * recovery code, checks a code that comes back, and sets the new password.
 */
final class LegacyPasswordResets implements PasswordResets
{
    /** Whether the request's visitor is signed in. */
    public function isSignedIn(): bool
    {
        return (bool) Idno::site()->session()->isLoggedIn();
    }

    /**
     * The account that uses this email address and may be sent a reset, or null. A closed or banned account, and an address the site blocks, get none.
     */
    public function accountForRequest(string $email): ?User
    {
        $user = User::getByEmail($email);

        return $user instanceof User && !$user->isClosed() && !$user->isBanned() && !Idno::site()->config()->emailIsBlocked($user->email) ? $user : null;
    }

    /**
     * Makes a recovery code for the account and saves it. Returns the code, or null when none could be made.
     */
    public function issueCode(User $account): ?string
    {
        $code = $account->addPasswordRecoveryCode();
        if (!$code) {
            return null;
        }
        $account->save(); // Save the recovery code to the user

        return (string) $code;
    }

    /**
     * Emails the recovery code to the account's address, with a link built from the address the member typed.
     */
    public function mailCode(User $account, string $email, #[\SensitiveParameter] string $code): void
    {
        $mail = new Email();
        $mail->addTo($account->email);
        $mail->setBodyFromTemplate('account/password', ['email' => $email, 'code' => $code]);
        $mail->send();
    }

    /**
     * The account for this address when the recovery code is right for it, otherwise null. Closed and banned accounts and blocked addresses never match.
     */
    public function memberFor(string $email, #[\SensitiveParameter] string $code): ?User
    {
        if ($email === '' || $code === '') {
            return null;
        }
        $user = User::getByEmail($email);
        if (!$user instanceof User || $user->isClosed() || $user->isBanned() || Idno::site()->config()->emailIsBlocked($user->email)) {
            return null;
        }

        return $user->passwordRecoveryCodeMatches($code) ? $user : null;
    }

    /** Returns the record id of the account. */
    public function accountId(User $account): string
    {
        return (string) $account->getID();
    }

    /** Whether the password meets the site's rules for a new password. */
    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool
    {
        return (bool) User::checkNewPasswordStrength($password);
    }

    /**
     * Sets the new password, discards the recovery code so it cannot be used again, and saves the account.
     */
    public function changePassword(User $account, #[\SensitiveParameter] string $password): void
    {
        $account->setPassword($password);
        $account->clearPasswordRecoveryCode();
        $account->save(true);
    }

    /** Whether the site can send email. */
    public function mailIsConfigured(): bool
    {
        return (bool) Email::isConfigured();
    }
}
