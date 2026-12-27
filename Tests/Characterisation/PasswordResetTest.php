<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The password-reset pages over HTTP (`/account/password`, which asks for a reset, and `/account/password/reset`, which sets the new password) on sites
 * of the test's own (a reset changes an account, so the site is not shared): the request page and its POST for each kind of address, with the mail it
 * sends; the reset form for each state of a recovery code; the reset's POST for each field it validates, with whether the old and the new password sign
 * in and whether the member's other session survives; a member who is signed in; the POSTs that are no form.
 *
 * The site is `SignInSiteCase`'s (Ada the administrator, Bob a member, Carol) with no posts of Bob's, a sender address, a member Erin whose recovery code
 * is four hours old, and a member Frank whose address is on the blocklist. `arm()` puts the accounts as every case starts from them: Bob has his password
 * and a recovery code of a fixed value dated now, Carol has none (or one, when asked), Erin's is expired.
 *
 * Held elsewhere: where a reset ends on a private site, no link for a blocked address or an account being deleted, the code in no redirect and no JSON and
 * only hashed in the database, a refused password by script or as JSON answered and not redirected, a password too long to store
 * (`PasswordResetFlowTest`); which address may reset and which code is current (`Tests/Kernel/LegacyPasswordResetsTest`); a reset clearing the login
 * throttle's count (`LoginThrottlingTest`); a reset ending every session (`PasswordChangeEndsOtherSessionsTest`); a banned member's link
 * (`BannedCredentialsTest`); the mail itself (`MailFlowsTest`, `Tests/Mail/PasswordResetMailPageTest`); a field sent as an array (`ArrayInputTest`);
 * the passwords never looked at while the code is wrong (`Tests/Unit/Http/Controller/Account/PasswordResetPagesTest`).
 */
final class PasswordResetTest extends SignInSiteCase
{
    private const NEW_PASSWORD = 'a-new-passphrase-77';

    private const CODE_BOB = '0123456789abcdef0123456789abcd11';

    private const CODE_CAROL = '0123456789abcdef0123456789abcd12';

    private const CODE_ERIN = '0123456789abcdef0123456789abcd13';

    private const WRONG_CODE = 'ffffffffffffffffffffffffffffffff';

    /** What the site stores of a recovery code: its hash. */
    private static function stored(string $code): string
    {
        return hash('sha256', $code);
    }

    /**
     * Says this test needs none of Bob's posts, so its site is seeded faster.
     */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /**
     * Seeds the shared site, adds Erin and Frank, and gives the site a sender address, a mail host, a title and a blocked address.
     */
    private function seedReset(): void
    {
        $this->seedSharedSite();
        $this->addUser('erin', self::PASSWORD, 'erin@example.com');
        $this->addUser('frank', self::PASSWORD, 'blocked@example.test');
        $this->assertTrue($this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $config->from_email = 'site@example.test';
        $config->smtp_host = 'mail.example.test';
        $config->title = 'Reset Test Site';
        $config->blocked_emails = ['blocked@example.test'];
        $config->save();

        return true;
        PHP));
    }

    /**
     * Puts the accounts as every case starts from them: Bob's password and a recovery code dated now (valid for three hours from the moment of seeding),
     * Carol none, Erin's four hours old; the throttle's counts and the mail the site has sent emptied.
     *
     * @param bool $carolHasACode Carol too has a valid code
     */
    private function arm(bool $carolHasACode = false): void
    {
        $code = str_replace(
            ['%PASSWORD%', '%BOB%', '%CAROL%', '%ERIN%', '%CAROL_CODE%'],
            [$this->literal(self::PASSWORD), $this->literal(self::CODE_BOB), $this->literal(self::CODE_CAROL), $this->literal(self::CODE_ERIN), $carolHasACode ? 'true' : 'false'],
            <<<'PHP'
            \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
            $set = static function (string $handle, $code, int $at): void {
                $user = \Idno\Entities\User::getByHandle($handle);
                $user->setPassword(%PASSWORD%);
                $user->password_recovery_code = $code === false ? false : \Idno\Entities\User::hashPasswordRecoveryCode($code);
                $user->password_recovery_code_time = $at;
                $user->save(true);
            };
            $set('bob', %BOB%, time());
            $set('carol', %CAROL_CODE% ? %CAROL% : false, time());
            $set('erin', %ERIN%, time() - 4 * 3600);

            return true;
            PHP
        );
        $this->assertTrue($this->runInSite($code));
        $this->clearTheThrottle();
        $this->mailSent();
    }

    /**
     * Reads what the site stores of an account's recovery code.
     *
     * @return array{code: string, hasCode: bool} the stored value of the code, and whether the account has a current one
     */
    private function recoveryOf(string $handle): array
    {
        $found = $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return ["code" => (string) $u->password_recovery_code, "hasCode" => (bool) $u->getPasswordRecoveryCode()];');
        $this->assertIsArray($found);

        return $found;
    }

    /** @return array<string, array{string, string}> the stored password hash and recovery code of Bob, Carol and Erin */
    private function accounts(): array
    {
        $found = $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $out = []; foreach (["bob", "carol", "erin"] as $h) { $u = \Idno\Entities\User::getByHandle($h); $out[$h] = [(string) $u->password, (string) $u->password_recovery_code]; } return $out;');
        $this->assertIsArray($found);

        return $found;
    }

    /** The mail the site has sent since the last call. @return list<array<string, mixed>> */
    private function mailSent(): array
    {
        return $this->site()->request('GET', '_test/mail/log')->json();
    }

    /** Whether the login form signs a member in with a password (one attempt, counted by the throttle). */
    private function signsIn(string $handle, string $password): bool
    {
        [$cookie, $token] = $this->visitorSession();
        $login = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie], ['__bTk' => $token, 'email' => $handle, 'password' => $password]);
        $cookie = self::sessionCookieOrNull($login) ?? $cookie;

        return $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => $cookie])->status === 200;
    }

    /**
     * A POST as a visitor's browser makes it (or in the session of the `cookie` given).
     *
     * @param string $path The page to post to, relative to the site's address.
     * @param array<string, mixed> $fields The form fields to send.
     * @param array{headers?: array<string, string>, token?: bool, cookie?: string, referer?: false} $options `headers` are sent too; `token` false leaves the
     *        form token out; `cookie` is the session to post in (a fresh visitor's otherwise); `referer` false leaves the Referer out.
     */
    private function post(string $path, array $fields, array $options = []): SiteResponse
    {
        if (isset($options['cookie'])) {
            $cookie = $options['cookie'];
            $token = $this->tokenWith(['Cookie' => $cookie]);
        } else {
            [$cookie, $token] = $this->visitorSession();
        }
        $headers = ['Cookie' => $cookie] + ($options['headers'] ?? []);
        if (($options['referer'] ?? true) !== false) {
            $headers += ['Referer' => $this->baseUrl() . ltrim(explode('?', $path)[0], '/')];
        }
        $body = (($options['token'] ?? true) ? ['__bTk' => $token] : []) + $fields;

        return $this->site()->request('POST', $path, $headers, $body);
    }

    /** A GET by a visitor's browser. @param array<string, string> $headers */
    private function get(string $path, array $headers = []): SiteResponse
    {
        return $this->site()->request('GET', $path, ['Cookie' => $this->visitorSession()[0]] + $headers);
    }

    /**
     * The fields of a reset of Bob's password with the given changes.
     *
     * @param array<string, mixed> $changed Fields to replace in, or add to, the valid reset.
     * @return array<string, mixed> The form fields to post.
     */
    private static function reset(array $changed = []): array
    {
        return $changed + ['email' => 'bob@example.com', 'code' => self::CODE_BOB, 'password' => self::NEW_PASSWORD, 'password2' => self::NEW_PASSWORD];
    }

    /** A request page that answered a script, a malformed Host or a signed request as it answers a visitor's browser, or warned of nothing on a site that cannot send mail. */
    public function testTheRequestPage(): void
    {
        $this->seedReset();
        $html = $this->get('/account/password');
        $this->assertSame(200, $html->status);
        $this->assertStringContainsString('no-store', (string) $html->header('Cache-Control'), 'the form holds the session\'s token');
        foreach (['email', '__bTk'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $html->body, $field);
        }
        $this->assertStringNotContainsString('idno-notice-warning', $html->body, 'a site that sends mail warns of nothing');
        $json = $this->get('/account/password?_t=json');
        $this->assertSame(200, $json->status, 'JSON');
        $this->assertSame('application/json', $json->header('Content-Type'), 'JSON');
        foreach (['/account/password/', '/account/password?sent=true', '/account/password?sent=true&_t=json'] as $path) {
            $this->assertSame(200, $this->get($path)->status, $path);
        }
        // a script's GET gets the headers of the same request that is not one, once each
        $xhr = $this->get('/account/password', ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $xhr->status, 'XHR');
        $this->assertSame($html->header('Content-Type'), $xhr->header('Content-Type'), 'XHR');
        $this->assertSame($html->header('Cache-Control'), $xhr->header('Cache-Control'), 'XHR');
        $this->assertCount(1, $xhr->lines('cache-control'), 'XHR');
        $this->assertSame(400, $this->site()->request('GET', '/account/password', ['Host' => 'bad host!'])->status, 'a malformed Host');
        foreach (['/account/password', '/account/password?_t=json'] as $path) {
            $this->assertSame(403, $this->site()->request('GET', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path))->status, 'signed: ' . $path);
        }

        // a site with no mail service warns the visitor, and answers a request for a link as it answers every other
        $this->assertTrue($this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->smtp_host = ""; $config->save(); return true;'));
        $this->assertStringContainsString('idno-notice-warning', $this->get('/account/password')->body, 'the warning of a site with no mail service');
        $this->arm();
        $answer = $this->post('/account/password', ['email' => 'nobody@example.com']);
        $this->assertSame(302, $answer->status, 'a request on a site with no mail service');
        $this->assertSame($this->baseUrl() . 'account/password/?sent=true', $answer->header('Location'));
    }

    /**
     * A member (or an administrator) who follows a reset link while signed in being shown "you don't have access" and told nothing of why, and a page that
     * acts for them anyway: a reset, a mailed code or a changed password, for themselves or for another account. Each of the four pages, each viewer, in
     * the web page and the JSON types (the redirect keeps a type other than the default, as the registration page's does).
     */
    public function testAMemberWhoIsSignedInIsSentHomeFromThePasswordResetPages(): void
    {
        $this->seedReset();
        $valid = '/account/password/reset?email=bob%40example.com&code=' . self::CODE_BOB;
        $carols = self::reset(['email' => 'carol@example.com', 'code' => self::CODE_CAROL]);
        $this->arm(true);
        $bob = $this->recoveryOf('bob');
        $carol = $this->recoveryOf('carol');
        $home = $this->baseUrl();

        foreach (['bob', 'ada'] as $handle) {
            // what: [method, path, fields, where the browser is sent]
            $requests = [
                'the request page' => ['GET', '/account/password', [], $home],
                'the request page, as JSON' => ['GET', '/account/password?_t=json', [], $home . '?_t=json'],
                'the page that says a link was sent' => ['GET', '/account/password?sent=true', [], $home],
                'the request for a link' => ['POST', '/account/password', ['email' => 'bob@example.com'], $home],
                'the request for a link for another member' => ['POST', '/account/password', ['email' => 'carol@example.com'], $home],
                'the reset form' => ['GET', $valid, [], $home],
                'the reset' => ['POST', '/account/password/reset', self::reset(), $home],
                'the reset of another member' => ['POST', '/account/password/reset', $carols, $home],
                'the reset with a wrong code' => ['POST', '/account/password/reset', self::reset(['code' => self::WRONG_CODE]), $home],
            ];
            foreach ($requests as $what => [$method, $path, $fields, $to]) {
                $cookie = $this->loginCookie($handle, self::PASSWORD);
                $headers = ['Cookie' => $cookie];
                if ($method === 'POST') {
                    $fields = ['__bTk' => $this->tokenWith($headers)] + $fields;
                }
                $answer = $this->site()->request($method, $path, $headers, $fields);
                $name = $handle . ': ' . $what;
                $this->assertSame(302, $answer->status, $name);
                $this->assertSame($to, $answer->header('Location'), $name . ' goes to the home page');
                $cookie = self::sessionCookieOrNull($answer) ?? $cookie;
                $landing = $this->site()->request('GET', '/', ['Cookie' => $cookie]);
                $cookie = self::sessionCookieOrNull($landing) ?? $cookie;
                $after = $this->site()->request('GET', '/', ['Cookie' => $cookie]);
                $this->assertGreaterThan(substr_count($after->body, 'class="idno-message '), substr_count($landing->body, 'class="idno-message '), $name . ': the home page says why, once');
            }
        }

        $this->assertSame($bob, $this->recoveryOf('bob'), 'Bob was issued no code and his was not used');
        $this->assertSame($carol, $this->recoveryOf('carol'), "Carol's code is untouched");
        $this->assertTrue($this->signsIn('bob', self::PASSWORD), "Bob's password is as it was");
        $this->assertTrue($this->signsIn('carol', self::PASSWORD), "Carol's password is as it was");
        $this->assertSame([], $this->mailSent(), 'no mail was sent');
    }

    /**
     * Catches: the two pages that are for visitors answering a signed-in member's script differently. A script's POST cannot be redirected, so the site ends
     * it with an empty answer at the page's status (the lifecycle's rule for a forward, which the registration page follows too).
     */
    public function testAScriptsPostBySomeoneSignedInIsAnsweredAsTheRegistrationPageAnswersIt(): void
    {
        $this->seedReset();
        $this->arm();
        $answers = [];
        foreach (['/account/password', '/account/password/reset', '/account/register'] as $path) {
            $cookie = $this->bobsSession();
            $answer = $this->site()->request('POST', $path, ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest'], ['__bTk' => $this->tokenWith(['Cookie' => $cookie])] + self::reset());
            $answers[$path] = [$answer->status, $answer->header('Location'), $answer->body];
        }

        $this->assertSame(200, $answers['/account/register'][0], 'the registration page ends it with an empty 200');
        $this->assertSame($answers['/account/register'], $answers['/account/password'], 'the request page agrees');
        $this->assertSame($answers['/account/register'], $answers['/account/password/reset'], 'the reset page agrees');
        $this->assertSame('', $answers['/account/register'][2]);
        $this->assertTrue($this->signsIn('bob', self::PASSWORD), 'nothing was changed');
    }

    /** A request for a link that told a visitor whether an address is a member's, mailed somebody it should not, or issued a code without the form token. */
    public function testRequestingAResetAnswersEveryAddressAlike(): void
    {
        $this->seedReset();
        $sent = $this->baseUrl() . 'account/password/?sent=true';
        $this->arm();
        $before = $this->recoveryOf('bob');
        $known = $this->post('/account/password', ['email' => 'bob@example.com']);
        $this->assertSame(302, $known->status);
        $this->assertSame($sent, $known->header('Location'));
        $mails = $this->mailSent();
        $this->assertCount(1, $mails, 'one mail was sent');
        $this->assertSame([['address' => 'bob@example.com', 'name' => '']], $mails[0]['to'], 'to the member');
        $this->assertSame(1, preg_match('#code=([0-9a-f]{32})#', (string) $mails[0]['text'], $m), 'the mail carries a code');
        $this->assertStringNotContainsString($m[1], $known->body . $known->header('Location'), 'the code is in no answer');
        $after = $this->recoveryOf('bob');
        $this->assertNotSame($before['code'], $after['code'], 'the request issues a new code');
        $this->assertTrue($after['hasCode']);
        $this->assertSame(self::stored($m[1]), $after['code'], 'the code mailed is the one stored, hashed');

        // [the fields, whether Bob is mailed]: every one is answered as a member's address is
        $cases = [
            'the address in capitals' => [['email' => 'BOB@Example.com'], true],
            'the address padded' => [['email' => ' bob@example.com '], false],
            'an address of nobody' => [['email' => 'nobody@example.com'], false],
            'a handle' => [['email' => 'bob'], false],
            'an empty address' => [['email' => ''], false],
            'no address' => [[], false],
            'an address that is a list' => [['email' => ['bob@example.com']], false],
            'a blocked address' => [['email' => 'blocked@example.test'], false],
        ];
        foreach ($cases as $case => [$fields, $mailed]) {
            $this->arm();
            $answer = $this->post('/account/password', $fields);
            $this->assertSame($known->status, $answer->status, $case . ': the answer a member\'s address gets');
            $this->assertSame($sent, $answer->header('Location'), $case . ': the answer a member\'s address gets');
            $this->assertCount($mailed ? 1 : 0, $this->mailSent(), $case . ($mailed ? ' mails Bob' : ' mails nobody'));
            if (!$mailed) {
                $this->assertSame(self::stored(self::CODE_BOB), $this->recoveryOf('bob')['code'], $case . ': Bob has the code he had');
            }
        }
        $this->assertFalse($this->recoveryOf('carol')['hasCode'], 'no other member was issued a code');

        // the request keeps its type, and a script's is answered, not redirected; the Referer is not needed
        $this->arm();
        $json = $this->post('/account/password?_t=json', ['email' => 'bob@example.com']);
        $this->assertSame(302, $json->status, 'JSON');
        $this->assertSame($sent . '&_t=json', $json->header('Location'), 'JSON');
        $this->assertCount(1, $this->mailSent(), 'JSON mails Bob');
        $this->assertSame(200, $this->post('/account/password', ['email' => 'bob@example.com'], ['headers' => ['X-Requested-With' => 'XMLHttpRequest']])->status, 'XHR');
        $this->assertCount(1, $this->mailSent(), 'XHR mails Bob');
        $this->assertSame($sent, $this->post('/account/password', ['email' => 'bob@example.com'], ['referer' => false])->header('Location'), 'no Referer');
        $this->assertCount(1, $this->mailSent(), 'with no Referer Bob is mailed');

        // no token, and a signed request: no code, no mail
        $this->arm();
        $noToken = $this->post('/account/password', ['email' => 'bob@example.com'], ['token' => false]);
        $this->assertSame(302, $noToken->status, 'no token');
        $this->assertSame($this->baseUrl(), $noToken->header('Location'), 'no token');
        $this->assertSame(403, $this->site()->request('POST', '/account/password', self::signedHeadersFor('bob', self::KEY_BOB, '/account/password'), ['email' => 'bob@example.com'])->status, 'signed');
        $this->assertSame([], $this->mailSent(), 'neither mails Bob');
        $this->assertSame(self::stored(self::CODE_BOB), $this->recoveryOf('bob')['code'], 'nor issues a code');

        // repeated requests: each issues a new code, and the earlier one stops working
        $this->arm();
        $codes = [];
        foreach ([1, 2] as $_) {
            $this->post('/account/password', ['email' => 'bob@example.com']);
            $mails = $this->mailSent();
            $this->assertCount(1, $mails);
            $this->assertSame(1, preg_match('#code=([0-9a-f]{32})#', (string) $mails[0]['text'], $m));
            $codes[] = $m[1];
        }
        $this->assertNotSame($codes[0], $codes[1]);
        $first = $this->get('/account/password/reset?email=bob%40example.com&code=' . $codes[0]);
        $this->assertSame(302, $first->status, 'the first code is refused');
        $this->assertSame($this->baseUrl() . 'account/password', $first->header('Location'));
        $this->assertSame(200, $this->get('/account/password/reset?email=bob%40example.com&code=' . $codes[1])->status, 'the second opens the form');
    }

    /** The link in the mail that did not set the password, left another session of the member open, could be used twice, or was written to the site's log. */
    public function testTheLinkInTheMailSetsANewPasswordOnce(): void
    {
        $this->seedReset();
        $this->arm();
        $this->post('/account/password', ['email' => 'bob@example.com']);
        $mails = $this->mailSent();
        $this->assertCount(1, $mails);
        $this->assertSame([['address' => 'bob@example.com', 'name' => '']], $mails[0]['to']);
        $this->assertSame(1, preg_match('#account/password/reset/\?email=([^&\s"]+)&code=([0-9a-f]+)#', $mails[0]['text'], $m));
        $this->assertSame('bob%40example.com', $m[1]);
        $path = '/account/password/reset/?email=' . $m[1] . '&code=' . $m[2];
        $form = $this->get($path);
        $this->assertSame(200, $form->status, 'the link opens the form');
        foreach (['password', 'password2', 'code', '__bTk'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $form->body, $field);
        }

        $bobs = $this->bobsSession();
        $answer = $this->post('/account/password/reset', ['email' => 'bob@example.com', 'code' => $m[2], 'password' => self::NEW_PASSWORD, 'password2' => self::NEW_PASSWORD]);
        $this->assertSame(302, $answer->status);
        $this->assertSame($this->baseUrl() . 'session/login', $answer->header('Location'), 'to the sign-in page');
        $this->assertSame(404, $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => self::sessionCookieOrNull($answer) ?? ''])->status, 'the reset signs nobody in');
        $this->assertSame(404, $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => $bobs])->status, 'and ends Bob\'s other session');
        $this->assertTrue($this->signsIn('bob', self::NEW_PASSWORD), 'the new password signs in');
        $this->assertFalse($this->signsIn('bob', self::PASSWORD), 'the old one does not');
        $again = $this->get($path);
        $this->assertSame(302, $again->status, 'the link again');
        $this->assertSame($this->baseUrl() . 'account/password', $again->header('Location'), 'is refused');

        $this->assertStringNotContainsString($m[2], $this->serverLogContents(), 'the site\'s log holds no recovery code');
    }

    /** A reset form that opened for a code that is not the member's current one, or told a wrong address apart from a wrong code. */
    public function testTheResetFormForEachStateOfACode(): void
    {
        $this->seedReset();
        $this->arm(true);
        $valid = '/account/password/reset?email=bob%40example.com&code=' . self::CODE_BOB;
        $shown = [
            'a valid code' => $valid,
            'a valid code, with a slash' => '/account/password/reset/?email=bob%40example.com&code=' . self::CODE_BOB,
            'a valid code, the address in capitals' => '/account/password/reset?email=BOB%40example.com&code=' . self::CODE_BOB,
            'another member\'s valid code' => '/account/password/reset?email=carol%40example.com&code=' . self::CODE_CAROL,
            'a valid code, as JSON' => $valid . '&_t=json',
        ];
        foreach ($shown as $case => $path) {
            $this->assertSame(200, $this->get($path)->status, $case);
        }
        $html = $this->get($valid);
        $xhr = $this->get($valid, ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $xhr->status, 'XHR');
        $this->assertSame($html->header('Cache-Control'), $xhr->header('Cache-Control'), 'XHR');
        $this->assertCount(1, $xhr->lines('cache-control'), 'XHR');

        $refused = [
            'a wrong code' => 'email=bob%40example.com&code=' . self::WRONG_CODE,
            'the first half of the code' => 'email=bob%40example.com&code=' . substr(self::CODE_BOB, 0, 16),
            'the code in capitals' => 'email=bob%40example.com&code=' . strtoupper(self::CODE_BOB),
            'no code' => 'email=bob%40example.com',
            'no address' => 'code=' . self::CODE_BOB,
            'nothing' => '',
            'empty values' => 'email=&code=',
            'zeroes' => 'email=0&code=0',
            'an address of nobody' => 'email=nobody%40example.com&code=' . self::CODE_BOB,
            'another member\'s address' => 'email=carol%40example.com&code=' . self::CODE_BOB,
            'an expired code' => 'email=erin%40example.com&code=' . self::CODE_ERIN,
            'a handle for the address' => 'email=bob&code=' . self::CODE_BOB,
            'an address that is markup' => 'email=' . rawurlencode('"><x-canary a=\'1') . '&code=' . self::CODE_BOB,
        ];
        foreach ($refused as $case => $query) {
            $answer = $this->get('/account/password/reset' . ($query === '' ? '' : '?' . $query));
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame($this->baseUrl() . 'account/password', $answer->header('Location'), $case . ': the one refusal, which carries no code');
        }
        $json = $this->get('/account/password/reset?_t=json&email=bob%40example.com&code=' . self::WRONG_CODE);
        $this->assertSame($this->baseUrl() . 'account/password?_t=json', $json->header('Location'), 'a wrong code, as JSON, keeps its type');

        foreach ([$valid, $valid . '&_t=json'] as $path) {
            $this->assertSame(403, $this->site()->request('GET', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path))->status, 'signed: ' . $path);
        }
        $this->assertSame(400, $this->site()->request('GET', $valid, ['Host' => 'bad host!'])->status, 'a malformed Host');
        $this->assertTrue($this->recoveryOf('bob')['hasCode'], 'opening the form uses nothing up');
    }

    /** A reset that did not set the password typed, left the code usable, or set a password the site should refuse. */
    public function testResettingAPassword(): void
    {
        $this->seedReset();
        $path = '/account/password/reset';
        $login = $this->baseUrl() . 'session/login';
        $this->arm();
        $answer = $this->post($path, self::reset());
        $this->assertSame(302, $answer->status);
        $this->assertSame($login, $answer->header('Location'));
        $this->assertFalse($this->recoveryOf('bob')['hasCode'], 'the code is used up');
        $used = $this->post($path, self::reset(['password' => 'another-passphrase-88', 'password2' => 'another-passphrase-88']));
        $this->assertSame($this->baseUrl() . 'account/password', $used->header('Location'), 'a used code is refused');
        $this->assertTrue($this->signsIn('bob', self::NEW_PASSWORD), 'the new password signs in');
        $this->assertFalse($this->signsIn('bob', 'another-passphrase-88'), 'the used code set nothing');

        // [the changes, the Location, the password that then signs in]
        $accepted = [
            'as JSON' => [[], ['path' => $path . '?_t=json'], $login . '?_t=json', self::NEW_PASSWORD],
            'with no Referer' => [[], ['referer' => false], $login, self::NEW_PASSWORD],
            'a password with spaces round it' => [['password' => '  ' . self::NEW_PASSWORD . '  ', 'password2' => self::NEW_PASSWORD], [], $login, self::NEW_PASSWORD],
            'the address in capitals' => [['email' => 'BOB@Example.com'], [], $login, self::NEW_PASSWORD],
            'the shortest password' => [['password' => 'abc1234567', 'password2' => 'abc1234567'], [], $login, 'abc1234567'],
            'a password of eighty bytes' => [['password' => str_repeat('ab', 40), 'password2' => str_repeat('ab', 40)], [], $login, str_repeat('ab', 40)],
        ];
        foreach ($accepted as $case => [$changed, $options, $to, $password]) {
            $this->arm();
            $answer = $this->post($options['path'] ?? $path, self::reset($changed), $options);
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame($to, $answer->header('Location'), $case);
            $this->assertTrue($this->signsIn('bob', $password), $case . ': the password signs in');
        }
        $this->assertFalse($this->signsIn('bob', substr(str_repeat('ab', 40), 0, 72)), 'the first 72 bytes of a longer password do not');
        $this->arm();
        $this->assertSame(200, $this->post($path, self::reset(), ['headers' => ['X-Requested-With' => 'XMLHttpRequest']])->status, 'a script\'s reset');
        $this->assertTrue($this->signsIn('bob', self::NEW_PASSWORD), 'a script\'s reset sets the password');

        // passwords the page refuses: the form again in the answer (no redirect, so no code in an address), nothing changed, the code kept
        $refused = [
            'passwords that differ' => ['password2' => self::NEW_PASSWORD . 'x'],
            'empty passwords' => ['password' => '', 'password2' => ''],
            'a password of nine' => ['password' => 'abc123456', 'password2' => 'abc123456'],
            'spaces for a password' => ['password' => '            ', 'password2' => '            '],
        ];
        foreach ($refused as $case => $changed) {
            $this->arm();
            $before = $this->accounts();
            $answer = $this->post($path, self::reset($changed));
            $this->assertSame(400, $answer->status, $case);
            $this->assertNull($answer->header('Location'), $case);
            $this->assertStringNotContainsString(self::NEW_PASSWORD, $answer->body, $case . ': the password typed is not printed back');
            $this->assertSame($before, $this->accounts(), $case . ' changes nothing and keeps the code');
        }
    }

    /** A code that is not right (wrong, another member's, expired) or a request that is no form changing a password, using a code up, or told apart from the rest. */
    public function testAResetWithACodeThatIsNotRightOrNoFormChangesNothing(): void
    {
        $this->seedReset();
        $path = '/account/password/reset';
        $refused = [
            'a wrong code' => ['code' => self::WRONG_CODE],
            'no code' => ['code' => ''],
            'no address' => ['email' => ''],
            'an address of nobody' => ['email' => 'nobody@example.com'],
            'another member\'s address and Bob\'s code' => ['email' => 'carol@example.com'],
            'another member\'s address and no code' => ['email' => 'carol@example.com', 'code' => ''],
            'an expired code' => ['email' => 'erin@example.com', 'code' => self::CODE_ERIN],
            'a handle for the address' => ['email' => 'bob'],
            'a wrong code and a weak password' => ['code' => self::WRONG_CODE, 'password' => 'abc', 'password2' => 'abc'],
        ];
        $this->arm(true);
        $before = $this->accounts();
        foreach ($refused as $case => $changed) {
            $answer = $this->post($path, self::reset($changed));
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame($this->baseUrl() . 'account/password', $answer->header('Location'), $case . ': the one refusal');
            $this->assertSame($before, $this->accounts(), $case . ' changes nothing');
        }
        $none = $this->post($path, []);
        $this->assertSame($this->baseUrl() . 'account/password', $none->header('Location'), 'no fields');
        $json = $this->post($path . '?_t=json', self::reset(['code' => self::WRONG_CODE]));
        $this->assertSame($this->baseUrl() . 'account/password?_t=json', $json->header('Location'), 'a wrong code, as JSON, keeps its type');

        // no form token, as a browser and as JSON: sent home; as a script: the site's 403 page; signed: refused
        $noToken = [
            'no token' => [$path, [], 302, $this->baseUrl()],
            'no token, as JSON' => [$path . '?_t=json', [], 302, $this->baseUrl() . '?_t=json'],
            'no token, by a script' => [$path, ['X-Requested-With' => 'XMLHttpRequest'], 403, null],
        ];
        foreach ($noToken as $case => [$to, $headers, $status, $location]) {
            $answer = $this->post($to, self::reset(), ['token' => false, 'headers' => $headers]);
            $this->assertSame($status, $answer->status, $case);
            $this->assertSame($location, $answer->header('Location'), $case);
        }
        $this->assertSame(403, $this->site()->request('POST', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path), self::reset())->status, 'signed');
        $this->assertSame($before, $this->accounts(), 'none of them changed anything');

        // the other methods, by a visitor with the token in the address and with none: the site's 404 page
        [$cookie, $token] = $this->visitorSession();
        foreach (['/account/password', $path] as $page) {
            foreach (['PUT', 'DELETE'] as $method) {
                $this->assertSame(404, $this->site()->request($method, $page, [], self::reset())->status, $method . ' ' . $page);
                $this->assertSame(404, $this->site()->request($method, $page . '?__bTk=' . $token, ['Cookie' => $cookie], self::reset())->status, $method . ' ' . $page . ' with a token');
            }
        }
        $this->assertSame($before, $this->accounts(), 'no PUT or DELETE reset anything');
        $this->assertSame([], $this->mailSent(), 'and no mail was sent');
    }
}
