<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The sign-in pages over HTTP (`/session/login`, `/session/logout`, `/currentUser`) on `SignInSiteCase`'s site (Ada the administrator, Bob a member,
 * Carol): where the login form sends a browser, which logins sign nobody in, signing in while signed in, the login and logout of a script, a signed
 * request's answer, what the current-user page hands out, and the methods the pages do not take.
 *
 * The rest of what the pages do is held elsewhere: where a login and a logout redirect, a new session id on sign-in, the same answer for a wrong password
 * and an unknown name, the logout's rules (`LoginFlowTest`); the throttle (`LoginThrottlingTest`, `Tests/Unit/Security/LoginThrottleTest`); the session
 * cookie (`SessionCookieTest`); signed requests and the sessions they carry (`StatelessAuthenticationTest`, `AuthMatrixTest`); a field sent as an array
 * (`ArrayInputTest`).
 */
final class SignInAndOutTest extends SignInSiteCase
{
    protected const SHARED_SITE = true;

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('SignInAndOutTest records no answer.');
    }

    /** Who a session belongs to, by its cookie: the display name, or null for nobody. */
    private function whoIs(string $cookie): ?string
    {
        $answer = $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => $cookie]);
        if ($answer->status === 404) {
            return null;
        }
        $this->assertSame(200, $answer->status);

        return (string) $answer->json()['user']['displayName'];
    }

    /** The page a visitor's login form will send the browser to once it signs in. */
    private static function formForward(SiteResponse $form): string
    {
        self::assertSame(1, preg_match('/<input type="hidden" name="fwd" value="([^"]*)"/', $form->body, $m), 'the form has a page to go to');

        return html_entity_decode($m[1], ENT_QUOTES);
    }

    /** A login form that carried another site's address would send a member there straight after they gave their password. */
    public function testTheLoginFormOnlyEverSendsABrowserToAPageOfThisSite(): void
    {
        $form = $this->site()->request('GET', '/session/login');
        $this->assertSame(200, $form->status);
        $this->assertStringContainsString('no-store', (string) $form->header('Cache-Control'), 'the form holds the session\'s token');
        foreach (['email', 'password', '__bTk'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $form->body, $field);
        }
        $this->assertSame($this->baseUrl(), self::formForward($form), 'the home page when none is asked for');
        $json = $this->site()->request('GET', '/session/login?_t=json');
        $this->assertSame(200, $json->status);
        $this->assertSame($this->baseUrl(), $json->json()['fwd'], 'the form of an app');

        $encode = static fn (string $address): string => rawurlencode(\Idno\Core\Webservice::base64UrlEncode($address));
        $cases = [
            'a page of the site' => [$encode('/account/settings/'), '/account/settings/'],
            'another site' => [$encode('https://evil.example/steal'), $this->baseUrl()],
            'a protocol-relative address' => [$encode('//evil.example/steal'), $this->baseUrl()],
            'the login page itself' => [$encode($this->baseUrl() . 'session/login'), $this->baseUrl()],
            'no base64' => [rawurlencode('!!not base64!!'), $this->baseUrl()],
            'nothing' => ['', $this->baseUrl()],
        ];
        foreach ($cases as $case => [$fwd, $expected]) {
            $form = $this->site()->request('GET', '/session/login?fwd=' . $fwd);
            $this->assertSame(200, $form->status, $case);
            $this->assertSame($expected, self::formForward($form), $case);
        }
    }

    /** A login without the form token that signed in would let another site sign a browser into an account of its choosing. */
    public function testALoginWithoutTheFormTokenSignsNobodyIn(): void
    {
        $this->clearTheThrottle();
        [$cookie] = $this->visitorSession();
        $login = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie], ['email' => 'bob', 'password' => self::PASSWORD]);
        $this->assertSame(302, $login->status);
        $this->assertNull($this->whoIs(self::sessionCookieOrNull($login) ?? $cookie));
        $this->clearTheThrottle();
    }

    /** A field left empty, or sent as a list (`email[]=bob`), that broke the page or signed someone in. */
    public function testALoginFieldThatIsEmptyOrNotTextIsAFailedLogin(): void
    {
        $this->clearTheThrottle();
        [$cookie, $token] = $this->visitorSession();
        $cases = [
            'an empty name' => ['email' => ''],
            'an empty password' => ['password' => ''],
            'a list for the name' => ['email' => ['bob']],
            'a list for the password' => ['password' => ['x']],
        ];
        foreach ($cases as $case => $field) {
            $login = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie], $field + ['__bTk' => $token, 'email' => 'bob', 'password' => self::PASSWORD]);
            $this->assertSame(302, $login->status, $case);
            $this->assertStringStartsWith($this->baseUrl() . 'session/login/?fwd=', (string) $login->header('Location'), $case . ': back to the form');
            $this->assertNull($this->whoIs(self::sessionCookieOrNull($login) ?? $cookie), $case . ': nobody is signed in');
        }
        $this->clearTheThrottle();
    }

    /** A member who signs in as someone else on a shared computer must become that account, in a session the first one's cookie does not open. */
    public function testSigningInWhileSignedInIsTheNewAccountInANewSession(): void
    {
        $this->clearTheThrottle();
        $bob = $this->bobsSession();
        $login = $this->site()->request('POST', '/session/login', ['Cookie' => $bob], ['__bTk' => $this->tokenWith(['Cookie' => $bob]), 'email' => 'ada', 'password' => self::PASSWORD]);
        $this->assertSame(302, $login->status);
        $ada = self::sessionCookie($login);
        $this->assertNotSame($bob, $ada, 'a new session id');
        $this->assertSame('Ada Admin', $this->whoIs($ada));
        $this->assertNotSame('Ada Admin', $this->whoIs($bob), 'the old id is not Ada');
        $this->clearTheThrottle();
    }

    /** The page a script reads to learn who is signed in names the member, and never hands out their API key or their password's hash. */
    public function testTheCurrentUserPageNamesTheMemberAndHoldsNoSecret(): void
    {
        foreach (['owner' => ['Bob Member', self::KEY_BOB], 'admin' => ['Ada Admin', self::KEY_ADA]] as $viewer => [$name, $key]) {
            $json = $this->site()->request('GET', '/currentUser?_t=json', $this->asViewer($viewer));
            $this->assertSame(200, $json->status, $viewer);
            $this->assertSame($name, $json->json()['user']['displayName'], $viewer);
            $page = $this->site()->request('GET', '/currentUser', $this->asViewer($viewer));
            $this->assertSame(200, $page->status, $viewer);
            foreach (['json' => $json, 'html' => $page] as $form => $answer) {
                $this->assertStringNotContainsString($key, $answer->body, $viewer . ' as ' . $form . ': the API key');
                $this->assertDoesNotMatchRegularExpression('/\$(2y|argon2id?)\$/', $answer->body, $viewer . ' as ' . $form . ': a password hash');
            }
            $this->assertArrayNotHasKey('apikey', $json->json()['user'], $viewer);
            $this->assertArrayNotHasKey('password', $json->json()['user'], $viewer);
        }
    }

    /** A script that signs in and out (an XHR POST) is answered in JSON, uncached, and its session follows the answer as a browser's does. */
    public function testAScriptSignsInAndOut(): void
    {
        $this->clearTheThrottle();
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        [$cookie, $token] = $this->visitorSession();
        $wrong = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie] + $xhr, ['__bTk' => $token, 'email' => 'bob', 'password' => 'not the password']);
        $right = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie] + $xhr, ['__bTk' => $token, 'email' => 'bob', 'password' => self::PASSWORD]);
        foreach (['a wrong password' => $wrong, 'the right one' => $right] as $case => $answer) {
            $this->assertSame(200, $answer->status, $case);
            $this->assertSame('application/json', $answer->header('Content-Type'), $case);
            $this->assertStringContainsString('no-store', (string) $answer->header('Cache-Control'), $case);
        }
        $this->assertNull($this->whoIs(self::sessionCookieOrNull($wrong) ?? $cookie), 'a wrong password signs nobody in');
        $signedIn = self::sessionCookieOrNull($right) ?? $cookie;
        $this->assertSame('Bob Member', $this->whoIs($signedIn));

        $out = $this->site()->request('POST', '/session/logout', ['Cookie' => $signedIn] + $xhr, ['__bTk' => $this->tokenWith(['Cookie' => $signedIn])]);
        $this->assertSame(200, $out->status);
        $this->assertSame('application/json', $out->header('Content-Type'));
        $this->assertNull($this->whoIs($signedIn), 'the session is over');
        $this->clearTheThrottle();
    }

    /** The `{"location": ...}` a signed request is told to go to, sent as `text/html`, is a page any other site's script could read. */
    public function testASignedRequestIsToldWhereToGoAsJson(): void
    {
        $this->clearTheThrottle();
        $cases = [
            'a login' => ['/session/login', ['email' => 'bob', 'password' => self::PASSWORD]],
            'a JSON login' => ['/session/login?_t=json', ['email' => 'bob', 'password' => self::PASSWORD]],
            'a logout' => ['/session/logout', null],
        ];
        foreach ($cases as $case => [$path, $fields]) {
            $answer = $this->site()->request('POST', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path), $fields);
            $this->assertSame(200, $answer->status, $case);
            $this->assertSame('application/json', $answer->header('Content-Type'), $case);
            $this->assertStringStartsWith($this->baseUrl(), (string) $answer->json()['location'], $case . ': a page of the site');
        }
        $this->clearTheThrottle();
    }

    /** A GET of the logout (a link or an image on another site), or a PUT or DELETE of any of the pages, that did something or signed the member out. */
    public function testMethodsThePagesDoNotTakeAreTheSites404AndSignNobodyOut(): void
    {
        $bob = ['Cookie' => $this->bobsSession()];
        $token = $this->tokenWith($bob);
        $x = ['body' => 'x'];
        $requests = [];
        foreach (['/session/login', '/session/logout', '/currentUser'] as $path) {
            foreach (['PUT', 'DELETE'] as $method) {
                $requests[$method . ' ' . $path] = [$method, $path, [], $x];
                $requests[$method . ' ' . $path . ' by Bob with a token'] = [$method, $path . '?__bTk=' . $token, $bob, $x];
            }
        }
        $requests['GET /session/logout'] = ['GET', '/session/logout', [], null];
        $requests['GET /session/logout by Bob'] = ['GET', '/session/logout', $bob, null];
        $requests['GET /session/logout?_t=json by Bob'] = ['GET', '/session/logout?_t=json', $bob, null];
        $requests['HEAD /session/logout by Bob'] = ['HEAD', '/session/logout', $bob, null];
        foreach ($requests as $case => [$method, $path, $headers, $body]) {
            $answer = $this->site()->request($method, $path, $headers, $body);
            $this->assertSame(404, $answer->status, $case);
            $this->assertNull($answer->header('Location'), $case);
        }
        $this->assertSame('Bob Member', $this->whoIs($bob['Cookie']), 'none of them signed Bob out');
    }
}
