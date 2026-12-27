<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A member banned on Idno 1.x (the stored `banned` is set) stays unable to sign in or to act through a session, an API key or a token, as 1.9 refused them,
 * and what they published stays where it was (1.9's ban refused the sign-in; it did not hide posts).
 */
final class BannedMemberTest extends PrivateSiteTestCase
{
    private const PASSWORD = 'correct-horse-battery-9';

    /** Marks the member with the handle as banned, with the reason "spam", as an upgrade from 1.x would leave them. */
    private function ban(string $handle): void
    {
        $this->assertTrue($this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); $u->banned = time(); $u->ban_reason = "spam"; return (bool) $u->save(true);'));
    }

    /**
     * Tries to sign the member in with the password, and returns the HTTP status of the account settings page then (200 means signed in).
     *
     * @param string $handle The member's handle, used as the sign-in name.
     * @return int The status the account settings page gave after the attempt.
     */
    private function logInAttempt(string $handle): int
    {
        $form = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $cookie], self::formToken($form->body, 'session/login') + ['email' => $handle, 'password' => self::PASSWORD]);
        $cookie = self::sessionCookieOrNull($login) ?? $cookie;

        return $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie])->status;
    }

    // Catches: a member banned on 1.x signing in with their password after the upgrade.
    public function testABannedMemberCannotSignInWithAPassword(): void
    {
        $this->addUser('ada', self::PASSWORD, null, true);
        $this->addUser('mia');
        $this->assertSame(200, $this->logInAttempt('mia'), 'a control: before the ban she signs in');

        $this->ban('mia');

        $this->assertNotSame(200, $this->logInAttempt('mia'));
    }

    // Catches: a banned member who was already signed in carrying on with the session they have.
    public function testABannedMembersOpenSessionEnds(): void
    {
        $this->addUser('ada', self::PASSWORD, null, true);
        $this->addUser('mia');
        $cookie = $this->loginCookie('mia', self::PASSWORD);

        $this->ban('mia');

        $this->assertNotSame(200, $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie])->status);
    }

    // Catches: a banned administrator's API key still being an access token.
    public function testABannedAdministratorsApiKeyIsNoAccessToken(): void
    {
        $this->addUser('ada', self::PASSWORD, null, true);
        $key = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getAPIkey();');
        $status = fn () => $this->site()->request('GET', 'micropub/endpoint?q=config', ['Authorization' => 'Bearer ' . $key])->status;
        $this->assertSame(200, $status(), 'a control: before the ban the key is a token');

        $this->ban('ada');

        $this->assertSame(401, $status());
    }

    // Catches: a banned member's posts disappearing: the ban stops the sign-in, it does not hide what they published.
    public function testABannedMembersPostsStayReadableByVisitors(): void
    {
        $this->addUser('ada', self::PASSWORD, null, true);
        $this->addUser('mia');
        $path = (string) $this->runInSite(<<<'PHP'
        $mia = \Idno\Entities\User::getByHandle('mia');
        $post = new \IdnoPlugins\Text\Entry();
        $post->setTitle('Before the ban');
        $post->body = '<p>Before the ban</p>';
        $post->setOwner($mia);
        $post->setAccess('PUBLIC');
        $post->save(true);
        return (string) parse_url($post->getURL(), PHP_URL_PATH);
        PHP);
        $this->ban('mia');

        $this->assertStringContainsString('Before the ban', $this->site()->request('GET', $path)->body);
    }
}
