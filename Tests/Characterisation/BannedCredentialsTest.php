<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A ban ends everything a member can act with, on the very next request, and lifting it makes each credential work again: the browser session that
 * predates the ban, a new sign-in, the API key, an IndieAuth access token (Micropub) and a password reset link. The site never ends up with no
 * administrator who can sign in, and only an administrator bans. Each test starts a site of its own.
 */
final class BannedCredentialsTest extends PrivateSiteTestCase
{
    private const PASSWORD = 'correct-horse-battery-9';

    /** Bans a member as the given administrator, in the site; true when the ban was saved. */
    private function ban(string $handle, string $by = 'ada'): bool
    {
        return (bool) $this->runInSite(
            '$by = \Idno\Entities\User::getByHandle(' . $this->literal($by) . '); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');'
            . ' return $u->ban("test", $by->getID()) && $u->save(true);'
        );
    }

    /** Lifts a member's ban, in the site, and asserts that it was saved. */
    private function unban(string $handle): void
    {
        $this->assertTrue((bool) $this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); $u->unban(); return (bool) $u->save(true);'));
    }

    /** How many statuses the member owns. */
    private function posts(string $handle): int
    {
        return (int) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ');'
            . ' return count(\IdnoPlugins\Status\Status::get(["owner" => $u->getID()], [], 100) ?: []);'
        );
    }

    /** The status the account settings page answers a request with the given cookie. */
    private function accountPage(string $cookie): int
    {
        return $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie])->status;
    }

    // Catches: a session that was open when the member was banned going on, a banned member signing in, and the ban not being lifted by lifting it.
    public function testABrowserSessionThatPredatesTheBanEndsAndASignInIsRefused(): void
    {
        $this->registerUser('ada');
        $this->addUser('mia');
        $cookie = $this->loginCookie('mia', self::PASSWORD);
        $this->assertSame(200, $this->accountPage($cookie), 'control: the session works');

        $this->assertTrue($this->ban('mia'));
        $this->assertNotSame(200, $this->accountPage($cookie), 'the session ends on the very next request');

        $form = $this->site()->request('GET', 'session/login');
        $session = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $session], self::formToken($form->body, 'session/login') + ['email' => 'mia', 'password' => self::PASSWORD]);
        $this->assertNotSame(200, $this->accountPage(self::sessionCookieOrNull($login) ?? $session), 'a sign-in is refused');

        $this->unban('mia');
        $this->assertSame(200, $this->accountPage($this->loginCookie('mia', self::PASSWORD)), 'once the ban is lifted the member signs in again');
    }

    // Catches: a banned member who types the right password getting the sign-in form back with no word about why nothing happened.
    public function testABannedMemberWithTheRightPasswordIsToldWhatAWrongPasswordIsTold(): void
    {
        $this->registerUser('ada');
        $this->addUser('mia');
        $this->assertTrue($this->ban('mia'));

        $form = $this->site()->request('GET', 'session/login');
        $session = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $session], self::formToken($form->body, 'session/login') + ['email' => 'mia', 'password' => self::PASSWORD]);
        $session = self::sessionCookieOrNull($login) ?? $session;
        $page = $this->site()->request('GET', 'session/login', ['Cookie' => $session]);
        $this->assertStringContainsString('That username or password isn\'t right', html_entity_decode($page->body, ENT_QUOTES), 'the sign-in page says the sign-in did not work');
        $this->assertStringNotContainsStringIgnoringCase('banned', $page->body, 'and does not say why');
    }

    // Catches: a banned member's API key still signing requests, so they keep posting after the ban.
    public function testTheApiKeyStopsSigningRequests(): void
    {
        $this->registerUser('ada');
        $this->addUser('mia');
        $key = $this->apiKeyOf('mia');
        $post = fn () => $this->site()->request('POST', 'status/edit', self::signedHeadersFor('mia', $key, '/status/edit'), ['body' => 'Signed post', 'access' => 'PUBLIC']);

        $post();
        $this->assertSame(1, $this->posts('mia'), 'control: a signed request posts');

        $this->assertTrue($this->ban('mia'));
        $post();
        $this->assertSame(1, $this->posts('mia'), 'a signed request of a banned member posts nothing');

        $this->unban('mia');
        $post();
        $this->assertSame(2, $this->posts('mia'));
    }

    // Catches: an IndieAuth access token, a Micropub client, or the API key of a banned administrator used as a token, still publishing.
    public function testAnAccessTokenAndAnAdministratorsKeyStopPublishing(): void
    {
        $this->registerUser('ada');
        $this->addUser('mia');
        $this->addUser('bea', self::PASSWORD, null, true);
        $token = (string) $this->runInSite(
            '$m = \Idno\Entities\User::getByHandle("mia"); return \Idno\Core\Idno::container()->get(\IdnoPlugins\IndiePub\Service\Tokens::class)'
            . '->issue($m, new \IdnoPlugins\IndiePub\Service\Grant($m->getID(), "https://client.example/", "https://client.example/cb", "create"));'
        );
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $publish = fn (string $bearer) => $this->site()->request('POST', 'micropub/endpoint', ['Authorization' => 'Bearer ' . $bearer], ['h' => 'entry', 'content' => 'By token']);

        $this->assertContains($publish($token)->status, [201, 202], 'control: the token publishes');
        $this->assertSame(1, $this->posts('mia'));

        $this->assertTrue($this->ban('mia'));
        $this->assertContains($publish($token)->status, [401, 403]);
        $this->assertSame(1, $this->posts('mia'), 'a banned member publishes nothing by token');

        $this->unban('mia');
        $this->assertContains($publish($token)->status, [201, 202]);
        $this->assertSame(2, $this->posts('mia'));

        // the API key of the site's first administrator is a token too (which one it is, the site says): it stops with the ban
        $config = fn (string $key) => $this->site()->request('GET', 'micropub/endpoint?q=config', ['Authorization' => 'Bearer ' . $key])->status;
        $holder = $config($this->apiKeyOf('ada')) === 200 ? 'ada' : 'bea';
        $other = $holder === 'ada' ? 'bea' : 'ada';
        $key = $this->apiKeyOf($holder);
        $this->assertSame(200, $config($key), 'control: an administrator\'s key is a token');
        $this->assertTrue($this->ban($holder, $other));
        $this->assertSame(401, $config($key));
    }

    // Catches: a password reset link, issued before the ban, letting a banned member set a password and sign in.
    public function testAPasswordResetLinkIssuedBeforeTheBanIsRefused(): void
    {
        $this->registerUser('ada');
        $this->addUser('mia');
        $code = (string) $this->runInSite('$u = \Idno\Entities\User::getByHandle("mia"); $c = $u->addPasswordRecoveryCode(); $u->save(true); return $c;');
        $this->assertNotSame('', $code);
        $link = 'account/password/reset/?email=' . rawurlencode('mia@example.com') . '&code=' . $code;
        $opened = $this->site()->request('GET', $link);
        $this->assertStringContainsString('name="password"', $opened->body, 'control: the link opens the form');
        $cookie = self::sessionCookie($opened);
        $fields = self::formToken($opened->body, 'account/password/reset');

        $this->assertTrue($this->ban('mia'));
        $this->assertStringNotContainsString('name="password"', $this->site()->request('GET', $link)->body);

        $this->site()->request('POST', 'account/password/reset', ['Cookie' => $cookie], $fields + ['email' => 'mia@example.com', 'code' => $code, 'password' => 'a-new-password-9-x', 'password2' => 'a-new-password-9-x']);
        $this->assertTrue((bool) $this->runInSite('return \Idno\Entities\User::getByHandle("mia")->checkPassword(' . $this->literal(self::PASSWORD) . ');'), 'the password is the one it was');
    }

    // Catches: a member, a banned administrator or the member themselves banning (only an administrator who can act bans someone else), and a ban leaving the banned administrator an administrator.
    public function testOnlyAnAdministratorWhoCanActBansSomeoneElse(): void
    {
        $this->registerUser('ada');
        $this->addUser('bea', self::PASSWORD, null, true);
        $this->addUser('mia');

        $this->assertFalse($this->ban('ada', 'ada'), 'nobody bans themselves');
        $this->assertFalse($this->ban('ada', 'mia'), 'a member does not ban');
        $this->assertTrue($this->ban('bea'), 'control: an administrator bans another');
        $this->assertFalse($this->ban('ada', 'bea'), 'a banned administrator does not ban');
        $this->assertSame(1, $this->runInSite('return \Idno\Entities\User::countUnbannedAdmins();'), 'the banned administrator is no administrator any more');
    }
}
