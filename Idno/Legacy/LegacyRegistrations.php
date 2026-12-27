<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\AccountRegistry;
use Idno\Core\Idno;
use Idno\Entities\Invitation;
use Idno\Entities\User;
use Idno\Exceptions\DatabaseBusyException;
use Idno\Http\Controller\Account\NewAccount;
use Idno\Http\Controller\Account\RegistrationAdmission;
use Idno\Http\Controller\Account\RegistrationInvitation;
use Idno\Http\Controller\Account\Registrations;

/**
 * Adapts the registration page to the legacy session, user entities and invitations: whether the site takes new members, whether an invitation is
 * good, whether a username or address is free, and the creation of the account, which uses up its invitation in the same database step.
 */
final class LegacyRegistrations implements Registrations
{
    /**
     * Whether the site has any account yet.
     */
    public function siteHasAccounts(): bool
    {
        return (bool) User::get();
    }

    /**
     * The name of the signed-in member, or null when nobody is signed in.
     */
    public function signedInName(): ?string
    {
        $session = Idno::site()->session();
        if (!$session->isLoggedIn()) {
            return null;
        }

        return (string) $session->currentUser()->getTitle();
    }

    /**
     * Whether anyone may register: registration is allowed in the settings and the site is not private. A private site takes invitations only.
     */
    public function isOpen(): bool
    {
        // A private site takes invitations only, whatever "Allow registration" says
        $config = Idno::site()->config();

        return !empty($config->open_registration) && empty($config->walled_garden);
    }

    /**
     * Whether the site has room for another member (a limit on the number of members can be set).
     */
    public function canAddUsers(): bool
    {
        return (bool) Idno::site()->config()->canAddUsers();
    }

    /**
     * Checks an invitation code for an email address. The result holds the invitation when it is good, and a message saying what is wrong when it is not.
     */
    public function checkInvitation(string $email, string $code): RegistrationAdmission
    {
        $check = Invitation::check($email, $code);
        $invitation = $check['invitation'];
        if (!$invitation instanceof Invitation) {
            return new RegistrationAdmission(null, (string) $check['problem']);
        }

        return new RegistrationAdmission(
            new RegistrationInvitation((string) $invitation->email, (bool) $invitation->makesAnAdministrator(), $invitation->getInviterName(), $invitation),
            (string) $check['problem']
        );
    }

    /**
     * Whether the site's settings do not allow this email address to register.
     */
    public function emailIsBlocked(string $email): bool
    {
        return (bool) Idno::site()->config()->emailIsBlocked($email);
    }

    /**
     * Whether a member with this email address exists.
     */
    public function accountExistsForEmail(string $email): bool
    {
        return (bool) User::getByEmail($email);
    }

    /**
     * Whether the username belongs to an account or is kept back by the site.
     */
    public function handleIsTaken(string $handle): bool
    {
        return (bool) (User::getByHandle($handle) ?: AccountRegistry::handleIsReserved($handle));
    }

    /**
     * Whether the password is strong enough for a new account.
     */
    public function passwordIsStrong(#[\SensitiveParameter] string $password): bool
    {
        return (bool) User::checkNewPasswordStrength($password);
    }

    /**
     * Asks the listeners of `user/register/validate` whether the submitted fields are acceptable. True when none refuses.
     */
    public function validates(array $fields): bool
    {
        return (bool) Idno::site()->events()->triggerEvent('user/register/validate', $fields, true);
    }

    /**
     * Makes the account in one database step: the invitation is used up first, an invitation that makes an administrator makes this account one, `site/newuser` is
     * triggered, and the account is saved. The result says whether it was made, the invitation was already used, the database was busy or the save failed.
     */
    public function create(string $email, string $handle, #[\SensitiveParameter] string $password, string $name, ?RegistrationInvitation $invitation): NewAccount
    {
        $user = new User();
        $user->email = $email;
        $user->handle = $handle;
        $user->setPassword($password);
        $user->setTitle($name);

        $source = $invitation?->handle;
        if ($source !== null && !$source instanceof Invitation) {
            throw new \InvalidArgumentException('The invitation was not made by this adapter.');
        }

        $site = Idno::site();
        $outcome = NewAccount::FAILED;
        try {
            $site->db()->atomically(
                function () use ($site, $user, $source, &$outcome) {
                    if ($source !== null && !$source->consume()) {
                        $outcome = NewAccount::USED;

                        return false;
                    }
                    // The role comes from the invitation as it is stored (consume() reads it again), never from the request
                    if ($source !== null && $source->makesAnAdministrator()) {
                        $user->setAdmin(true);
                    }
                    $site->events()->triggerEvent('site/newuser', ['user' => $user]); // Event hook for new user
                    if (!$user->save(true)) {
                        return false;
                    }
                    $outcome = NewAccount::MADE;

                    return true;
                }
            );
        } catch (DatabaseBusyException) {
            return new NewAccount(NewAccount::BUSY);
        }

        return $outcome === NewAccount::MADE ? new NewAccount($outcome, $user, (bool) $user->isAdmin()) : new NewAccount($outcome);
    }

    /**
     * Signs the new member in.
     */
    public function logOn(User $user): void
    {
        Idno::site()->session()->logUserOn($user);
    }
}
