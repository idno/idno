<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Install\AdministratorDetails;
use Idno\Install\FirstAdministrator;
use Idno\Translation\Message;

/**
 * Creates the site's first administrator for the web installer, with the legacy user entity, configuration and session: it checks the details,
 * saves the account, sets the site's title and the sender address of its email, and signs the new administrator in. It needs the legacy application.
 */
final class LegacyFirstAdministrator implements FirstAdministrator
{
    /**
     * Whether the site already has an administrator, whoever is signed in.
     */
    public function administratorExists(): bool
    {
        return (bool) $this->ignoringAccess(static fn () => User::getOne(['admin' => true]));
    }

    /**
     * What is wrong with the details, keyed by field: those the details themselves report, plus a username or email address already in use or not allowed, and a password too weak for the site. Empty when the account can be made.
     */
    public function problems(AdministratorDetails $details): array
    {
        $problems = $details->problems();
        $site = self::site();
        if (!isset($problems['handle']) && ($this->ignoringAccess(static fn () => User::getByHandle(strtolower($details->handle))) || \Idno\Core\AccountRegistry::handleIsReserved($details->handle))) {
            $problems['handle'] = Message::of('That username is already taken on this site. Choose another.');
        }
        if (!isset($problems['email'])) {
            if ($site->config()->emailIsBlocked($details->email)) {
                $problems['email'] = Message::of('That email address cannot be used on this site.');
            } elseif ($this->ignoringAccess(static fn () => User::getByEmail($details->email))) {
                $problems['email'] = Message::of('There is already an account with that email address on this site.');
            }
        }
        if (!isset($problems['password']) && !isset($problems['password2']) && !User::checkNewPasswordStrength(trim($details->password))) {
            $problems['password'] = Message::of('That password is not strong enough for this site. Choose a longer one.');
        }

        return $problems;
    }

    /**
     * Makes the administrator account and returns its record id. Also names the site after the administrator when it has no title yet, closes registration, and fires `site/firstadmin`. Throws a `\RuntimeException` when the site already has an administrator, the details are not valid, or the account cannot be saved.
     */
    public function create(AdministratorDetails $details, string $siteTitle): string
    {
        if ($this->administratorExists()) {
            throw new \RuntimeException('This site already has an administrator.');
        }
        if ($this->problems($details) !== []) {
            throw new \RuntimeException('The account\'s details are not valid.');
        }
        $site = self::site();

        $user = new User();
        $user->email = $details->email;
        $user->handle = strtolower($details->handle);
        $user->setPassword(trim($details->password));
        $user->setTitle($details->displayName());
        $user->setAdmin(true);

        $config = $site->config();
        $siteTitle = trim($siteTitle);
        if ($siteTitle !== '') {
            $config->title = $siteTitle;
        } elseif ($config->title == 'New Idno site' || empty($config->title)) {
            $config->title = $details->displayName() . '\'s Idno';
        }
        $config->open_registration = false;
        if (empty($config->from_email)) {
            $config->from_email = $details->email;
        }
        $config->save();

        $site->events()->triggerEvent('site/firstadmin', ['user' => $user]);
        if (!$user->save(true) || empty($user->getID())) {
            throw new \RuntimeException('The account could not be saved.');
        }

        return (string) $user->getID();
    }

    /**
     * Signs the account with this id in. Nothing happens when there is no such account.
     */
    public function signIn(string $id): void
    {
        $user = $this->ignoringAccess(static fn () => User::getByID($id));
        if ($user instanceof User) {
            self::site()->session()->logUserOn($user);
        }
    }

    /**
     * The legacy application, or an exception when it is not booted.
     */
    private static function site(): Idno
    {
        $site = Idno::site();
        if (!$site instanceof Idno) {
            throw new \LogicException('The first administrator needs the legacy application, which is not booted.');
        }

        return $site;
    }

    /**
     * Runs a lookup without the viewer's access rules: nobody is signed in while a site is set up.
     */
    private function ignoringAccess(\Closure $lookup): mixed
    {
        $db = self::site()->db();
        $before = $db->getIgnoreAccess();
        $db->setIgnoreAccess(true);
        try {
            return $lookup();
        } finally {
            $db->setIgnoreAccess($before);
        }
    }
}
