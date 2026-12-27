<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Page;
use Idno\Core\Idno;
use Idno\Core\Webservice;
use Idno\Entities\User;
use Idno\Http\Controller\Session\SignIn;

/**
 * Adapts the sign-in and sign-out pages to the legacy session and user entities: it finds the account for a username or email address, checks the
 * password, signs the member in or out, and builds the address of the sign-in page.
 */
final class LegacySignIn implements SignIn
{
    /**
     * The signed-in member, or null.
     */
    public function currentUser(): ?User
    {
        $user = Idno::site()->session()->currentUser();

        return $user instanceof User ? $user : null;
    }

    /**
     * Whether the request is a signed API request rather than a browser's.
     */
    public function isApiRequest(): bool
    {
        return (bool) Idno::site()->session()->isAPIRequest();
    }

    /**
     * The account whose username or, failing that, email address is this. Null when there is none.
     */
    public function accountFor(string $login): ?User
    {
        $user = User::getByHandle($login) ?: User::getByEmail($login);

        return $user instanceof User ? $user : null;
    }

    /**
     * Whether the password is the account's password.
     */
    public function checkPassword(User $user, #[\SensitiveParameter] string $password): bool
    {
        return (bool) $user->checkPassword($password);
    }

    /**
     * Whether the account may sign in: its address is not blocked and the account is not closed or banned.
     */
    public function mayLogOn(User $user): bool
    {
        return !Idno::site()->config()->emailIsBlocked($user->email) && !$user->isClosed() && !$user->isBanned();
    }

    /**
     * Signs the member in.
     */
    public function logOn(User $user): void
    {
        Idno::site()->session()->logUserOn($user);
    }

    /**
     * Signs the member out and starts a new session.
     */
    public function logOff(): void
    {
        $session = Idno::site()->session();
        $session->logUserOff();
        $session->startNewSession();
    }

    /**
     * The member's API key.
     */
    public function apiKey(User $user): string
    {
        return (string) $user->getAPIkey();
    }

    /**
     * Triggers a site event. The sign-in events are the audit trail of who signed in and out.
     */
    public function trigger(string $event, array $data): void
    {
        Idno::site()->events()->triggerEvent($event, $data);
    }

    /**
     * The template type of the request: `default`, `json`, and so on.
     */
    public function templateType(): string
    {
        return (string) Idno::site()->template()->getTemplateType();
    }

    /**
     * Whether the request came over HTTPS.
     */
    public function isSecure(): bool
    {
        return Page::isSSL();
    }

    /**
     * The site's title.
     */
    public function siteTitle(): string
    {
        return (string) Idno::site()->config()->title;
    }

    /**
     * The name the member is shown by.
     */
    public function userTitle(User $user): string
    {
        return (string) $user->getTitle();
    }

    /**
     * Decodes the URL-safe base64 value of a `fwd` (where to go after signing in) parameter.
     */
    public function decodeForward(string $value): string
    {
        return (string) Webservice::base64UrlDecode($value);
    }

    /**
     * The sign-in page's address on this site, set to send the member on to `$fwd` afterwards.
     */
    public function loginAddress(string $fwd): string
    {
        return Idno::site()->config()->getDisplayURL() . 'session/login/?fwd=' . Webservice::encodeValue($fwd);
    }
}
