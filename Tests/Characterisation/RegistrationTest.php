<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The registration page (`/account/register`) over HTTP, on sites of the test's own (a POST makes an account, so the site is not shared): the form to a
 * visitor of a site open to registration and of one that asks for an invitation, to a member and to a signed request; the POST for each field the page
 * validates, with whether an account now exists and who is signed in; the POSTs that are no form; the events a registration triggers; the user limit;
 * and the setting pinned closed by the boot configuration.
 *
 * The site is `SignInSiteCase`'s (Ada the administrator, Bob a member, Carol), with no posts of Bob's, invitations for `dana@example.test` and
 * `erin@example.test` (good for ever), one for `fran@example.test` that expired in March 2026, one for `gus@example.test` that makes an administrator,
 * and the address `blocked@example.test` on the blocklist. A site is open to registration unless the test closes it; a case that makes an account puts
 * the accounts, the invitations and the settings back as they were.
 *
 * Held elsewhere: who an invitation makes an administrator, the address the account takes, one link used twice, a private site taking invitations only,
 * a password too long to store, the reasons of a refused form shown once and what was typed printed as text (`InvitationRegistrationTest`); a closed
 * site's refusal ending the request (`RegistrationRefusalEndsTheRequestTest`); a site with no account yet (`SessionDataAcrossLoginTest`); a field sent as
 * an array (`ArrayInputTest`); a handle of `0` and a refused form's variables holding no password (`Tests/Unit/Http/Controller/Account/RegistrationPagesTest`);
 * a database that is busy (`RegistrationWhileTheDatabaseIsBusyTest`).
 */
final class RegistrationTest extends SignInSiteCase
{
    private const NEW_PASSWORD = 'a-new-passphrase-77';

    private const CODE_DANA = '0123456789abcdef0123456789abcd01';

    private const CODE_ERIN = '0123456789abcdef0123456789abcd02';

    private const CODE_FRAN = '0123456789abcdef0123456789abcd03';

    private const CODE_FRAN_RESENT = '0123456789abcdef0123456789abcd04';

    private const CODE_GUS = '0123456789abcdef0123456789abcd05';

    /**
     * This page's tests need no content owned by a member, so the shared site is seeded without it.
     */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    private string $eventsDirectory = '';

    /** The directory the registration events are recorded in, and the mode of the listeners is chosen by (`RegistrationEventHook`). */
    private function eventsDirectory(): string
    {
        if ($this->eventsDirectory === '') {
            $this->eventsDirectory = sys_get_temp_dir() . '/idno-registration-events-' . bin2hex(random_bytes(6));
            mkdir($this->eventsDirectory, 0700);
        }

        return $this->eventsDirectory;
    }

    /**
     * Lets the registration events of the site be recorded in a directory, and pins registration closed in the boot configuration for the
     * tests that ask for that.
     */
    protected function siteEnvironment(): array
    {
        $environment = ['IDNO_TEST_REGISTRATION_EVENTS' => $this->eventsDirectory()];
        if (str_contains($this->getName(false), 'BootConfiguration')) {
            // the setting is pinned closed by the boot configuration, whatever the stored one says
            $environment['IDNO_OPEN_REGISTRATION'] = '0';
        }

        return $environment;
    }

    /**
     * Removes the recorded registration events and their directory.
     */
    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->eventsDirectory !== '') {
            array_map('unlink', glob($this->eventsDirectory . '/*') ?: []);
            rmdir($this->eventsDirectory);
        }
    }

    /** What the listeners of the registration's events saw since the last call (the name, and the handle when there is one), and forgets it. @return list<string> */
    private function events(): array
    {
        $file = $this->eventsDirectory() . '/events.jsonl';
        $seen = [];
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $event = json_decode($line, true);
            $seen[] = $event['event'] . ($event['handle'] !== null ? ':' . $event['handle'] : '');
        }
        @unlink($file);

        return $seen;
    }

    /** Makes the listeners answer false for one event (`deny-add`, `veto-validate`, `weak-password`), or none (''). */
    private function mode(string $mode): void
    {
        file_put_contents($this->eventsDirectory() . '/mode', $mode);
    }

    /** The handle of the member a session cookie belongs to, or null for nobody. */
    private function whoIs(string $cookie): ?string
    {
        $who = $this->site()->request('GET', '/currentUser?_t=json', ['Cookie' => $cookie]);
        if ($who->status !== 200) {
            return null;
        }

        return preg_match('#/profile/([^/?]+)#', (string) ($who->json()['user']['url'] ?? ''), $m) === 1 ? $m[1] : null;
    }

    /** Whether a login with a password signs the browser in as the handle. */
    private function canSignIn(string $handle, string $password): bool
    {
        [$cookie, $token] = $this->visitorSession();
        $login = $this->site()->request('POST', '/session/login', ['Cookie' => $cookie], ['__bTk' => $token, 'email' => $handle, 'password' => $password]);

        return $this->whoIs(self::sessionCookieOrNull($login) ?? $cookie) === $handle;
    }

    /** A GET of the page by a visitor's browser (or in the session of the cookie given). @param array<string, string> $headers */
    private function visit(string $path, ?string $cookie = null, array $headers = []): SiteResponse
    {
        return $this->site()->request('GET', $path, ['Cookie' => $cookie ?? $this->visitorSession()[0]] + $headers);
    }

    /**
     * A POST of a registration as a browser makes it: the answer, and the session cookie the browser holds after it.
     *
     * @param array<string, mixed> $fields The fields of the registration form to post
     * @param array{path?: string, headers?: array<string, string>, token?: bool, cookie?: string, referer?: bool} $options What to change about the
     *        request: the path to post to, more headers, `token` false to send no form token, `cookie` to use that session instead of a new
     *        visitor's, `referer` false to send no referer
     *
     * @return array{SiteResponse, string} The site's answer and the session cookie the browser holds afterwards
     */
    private function post(array $fields, array $options = []): array
    {
        if (isset($options['cookie'])) {
            $cookie = $options['cookie'];
            $token = $this->tokenWith(['Cookie' => $cookie]);
        } else {
            [$cookie, $token] = $this->visitorSession();
        }
        $this->events();
        $headers = ['Cookie' => $cookie] + ($options['headers'] ?? []);
        if ($options['referer'] ?? true) {
            $headers += ['Referer' => $this->baseUrl() . 'account/register'];
        }
        $body = (($options['token'] ?? true) ? ['__bTk' => $token] : []) + $fields;
        $answer = $this->site()->request('POST', $options['path'] ?? '/account/register', $headers, $body);

        return [$answer, self::sessionCookieOrNull($answer) ?? $cookie];
    }

    /** The answer of a POST of a registration (see post()). @param array<string, mixed> $fields @param array<string, mixed> $options */
    private function register(array $fields, array $options = []): SiteResponse
    {
        return $this->post($fields, $options)[0];
    }

    /** The fields of a valid registration. @return array<string, string> */
    private static function dana(): array
    {
        return ['name' => 'Dana Newcomer', 'handle' => 'dana', 'email' => 'dana@example.test', 'password' => self::NEW_PASSWORD, 'password2' => self::NEW_PASSWORD];
    }

    /** Seeds the site and puts the registration state in place. */
    private function seedRegistration(bool $open = true): void
    {
        $this->seedSharedSite();
        $this->putBack($open);
    }

    /** Removes every account but the three seeded ones and every invitation, writes the invitations, the blocklist and the registration setting. */
    private function putBack(bool $open): void
    {
        $code = str_replace(
            ['%OPEN%', '%DANA%', '%ERIN%', '%FRAN%', '%GUS%'],
            [$open ? 'true' : 'false', $this->literal(self::CODE_DANA), $this->literal(self::CODE_ERIN), $this->literal(self::CODE_FRAN), $this->literal(self::CODE_GUS)],
            <<<'PHP'
            $site = \Idno\Core\Idno::site();
            $site->db()->setIgnoreAccess(true);
            foreach (\Idno\Entities\User::get([], [], 100) ?: [] as $user) {
                if (!in_array($user->handle, ['ada', 'bob', 'carol'], true)) {
                    $user->delete();
                    \Idno\Core\AccountRegistry::releaseHandle((string) $user->handle); // (a deleted account's handle is kept back)
                }
            }
            foreach (\Idno\Entities\Invitation::get([], [], 100) ?: [] as $invitation) {
                $invitation->delete();
            }
            $ada = \Idno\Entities\User::getByHandle('ada');
            $make = static function (string $id, string $email, string $code, string $expires, string $role) use ($ada): void {
                $invitation = new \Idno\Entities\Invitation();
                $invitation->_id = $id;
                $invitation->setRole($role);
                $invitation->email = $email;
                $invitation->code = $code;
                $invitation->created = (int) strtotime('2026-03-01 12:00:00 UTC');
                $invitation->expires = (int) strtotime($expires);
                $invitation->inviter_name = 'Ada Admin';
                $invitation->invited_by = $ada->getID();
                if (!$invitation->save(true)) {
                    throw new \RuntimeException('invitation not saved');
                }
            };
            $make('00000000000040008000000000000101', 'dana@example.test', %DANA%, '2100-01-01 00:00:00 UTC', 'member');
            $make('00000000000040008000000000000102', 'erin@example.test', %ERIN%, '2100-01-01 00:00:00 UTC', 'member');
            $make('00000000000040008000000000000104', 'fran@example.test', %FRAN%, '2026-03-15 12:00:00 UTC', 'member');
            $make('00000000000040008000000000000105', 'gus@example.test', %GUS%, '2100-01-01 00:00:00 UTC', 'admin');
            $site->config()->open_registration = %OPEN%;
            $site->config()->blocked_emails = ['blocked@example.test'];
            $site->config()->save();

            return true;
            PHP
        );
        $this->assertTrue($this->runInSite($code));
    }

    /** Fran's expired invitation as an administrator's "Send again" leaves it: its time starts again and it has a new code. */
    private function resendFrans(): void
    {
        $this->assertTrue($this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $i = \Idno\Entities\Invitation::getByEmail("fran@example.test"); $i->renew(); $i->code = ' . $this->literal(self::CODE_FRAN_RESENT) . '; return (bool) $i->save(true);'));
    }

    /** Withdraws Dana's invitation, as the Users page does it. */
    private function withdrawDanas(): void
    {
        $this->assertTrue($this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return (bool) \Idno\Entities\Invitation::getByEmail("dana@example.test")->delete();'));
    }

    /** The handles of the accounts the site has, sorted. @return list<string> */
    private function handles(): array
    {
        $found = $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $h = array_map(static fn ($u) => (string) $u->handle, \Idno\Entities\User::get([], [], 100) ?: []); sort($h); return $h;');
        $this->assertIsArray($found);

        return $found;
    }

    /** Whether the invitation for an address is still there. */
    private function invitationFor(string $email): bool
    {
        return (bool) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return (bool) \Idno\Entities\Invitation::getByEmail(' . $this->literal($email) . ');');
    }

    /**
     * Reads the account with a handle from the site.
     *
     * @return array<string, mixed> The handle, email, title and administrator flag the site stores; empty when there is no such account
     */
    private function accountOf(string $handle): array
    {
        $found = $this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return $u ? ["handle" => (string) $u->handle, "email" => (string) $u->email, "title" => (string) $u->getTitle(), "admin" => (bool) $u->admin] : [];');
        $this->assertIsArray($found);

        return $found;
    }

    /** A form that answered differently to a visitor, a script, a member or a signed request than the rules below would hand out the page to the wrong caller. */
    public function testTheFormOnASiteOpenToRegistration(): void
    {
        $this->seedRegistration();
        $html = $this->visit('/account/register');
        $this->assertSame(200, $html->status);
        $this->assertStringStartsWith('text/html', (string) $html->header('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $html->header('Cache-Control'), 'the form holds the session\'s token');
        foreach (['name', 'handle', 'email', 'password', 'password2', '__bTk'] as $field) {
            $this->assertStringContainsString('name="' . $field . '"', $html->body, $field);
        }
        $json = $this->visit('/account/register?_t=json');
        $this->assertSame(200, $json->status, 'JSON');
        $this->assertSame('application/json', $json->header('Content-Type'), 'JSON');
        $this->assertSame(200, $this->visit('/account/register/')->status, 'with a slash');

        // a script's GET gets the headers of the same request that is not one (once each: no second Cache-Control line)
        $xhr = $this->visit('/account/register', null, ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $xhr->status, 'XHR');
        $this->assertSame($html->header('Content-Type'), $xhr->header('Content-Type'), 'XHR');
        $this->assertSame($html->header('Cache-Control'), $xhr->header('Cache-Control'), 'XHR');
        $this->assertCount(1, $xhr->lines('cache-control'), 'XHR');
        $this->assertStringContainsString('name="handle"', $xhr->body, 'XHR: the form');

        // JSONP of an /account page is the HTML page, never a script any site can load
        $jsonp = $this->visit('/account/register?_t=jsonp&callback=f');
        $this->assertSame(200, $jsonp->status, 'JSONP');
        $this->assertStringStartsWith('text/html', (string) $jsonp->header('Content-Type'), 'JSONP');
        $this->assertSame('nosniff', $jsonp->header('X-Content-Type-Options'), 'JSONP');
        $this->assertStringStartsWith('<!DOCTYPE html>', ltrim($jsonp->body), 'JSONP: a page, not a callback wrapped around JSON');

        // a code is checked on an open site too: an invitation's is the form, one that is none is refused, and what was typed is not markup
        $this->assertSame(200, $this->visit('/account/register?email=dana%40example.test&code=' . self::CODE_DANA)->status, 'an invitation\'s code');
        $hostile = $this->visit('/account/register?email=' . rawurlencode('"><x-canary a=\'1') . '&code=' . rawurlencode('"><x-canary a=\'2'));
        $this->assertSame(403, $hostile->status, 'a code that is no invitation');
        $this->assertStringNotContainsString('<x-canary', $hostile->body, 'what was typed is not markup');

        // a member is sent home, keeping the type asked for; a signed request is refused: it is an account page
        $bob = $this->bobsSession();
        foreach (['/account/register' => $this->baseUrl(), '/account/register?_t=json' => $this->baseUrl() . '?_t=json'] as $path => $home) {
            $answer = $this->visit($path, $bob);
            $this->assertSame(302, $answer->status, 'Bob: ' . $path);
            $this->assertSame($home, $answer->header('Location'), 'Bob: ' . $path);
            $this->assertSame(403, $this->site()->request('GET', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path))->status, 'signed: ' . $path);
        }
        $this->assertSame(400, $this->site()->request('GET', '/account/register', ['Host' => 'bad host!'])->status, 'a malformed Host');
    }

    /** An invitation link that opened the form when it should not (wrong, expired, withdrawn, replaced), or a valid one that was refused or leaked its code. */
    public function testTheFormOnASiteThatAsksForAnInvitation(): void
    {
        $this->seedRegistration(false);
        $dana = 'email=dana%40example.test&code=';
        $refused = [
            'no code' => '',
            'no code, as JSON' => '_t=json',
            'a wrong code' => $dana . 'ffffffffffffffffffffffffffffffff',
            'a code and no address' => 'code=' . self::CODE_DANA,
            'an address and no code' => 'email=dana%40example.test',
            'the code of another address' => $dana . self::CODE_ERIN,
            'an expired code' => 'email=fran%40example.test&code=' . self::CODE_FRAN,
            'an expired code, as JSON' => '_t=json&email=fran%40example.test&code=' . self::CODE_FRAN,
        ];
        foreach ($refused as $case => $query) {
            $this->assertSame(403, $this->visit('/account/register?' . $query)->status, $case);
        }
        $shown = [
            'a valid code' => $dana . self::CODE_DANA,
            'a valid code, the address in capitals' => 'email=DANA%40example.test&code=' . self::CODE_DANA,
            'an administrator\'s invitation' => 'email=gus%40example.test&code=' . self::CODE_GUS,
        ];
        foreach ($shown as $case => $query) {
            $answer = $this->visit('/account/register?' . $query);
            $this->assertSame(200, $answer->status, $case);
            $this->assertSame('no-referrer', $answer->header('Referrer-Policy'), $case . ': the address carries the code, which no Referer may pass on');
        }
        $this->assertStringContainsString('name="code" value="' . self::CODE_DANA . '"', $this->visit('/account/register?' . $dana . self::CODE_DANA)->body, 'the form carries the code on');
        $json = $this->visit('/account/register?_t=json&' . $dana . self::CODE_DANA);
        $this->assertSame(200, $json->status, 'a valid code, as JSON');
        $this->assertStringNotContainsString(self::CODE_DANA, $json->body, 'the code is no variable of the page');

        // an invitation sent again: its old link is refused, its new one opens the form; a withdrawn one is refused
        $this->resendFrans();
        $this->assertSame(403, $this->visit('/account/register?email=fran%40example.test&code=' . self::CODE_FRAN)->status, 'the old code of a resent invitation');
        $this->assertSame(200, $this->visit('/account/register?email=fran%40example.test&code=' . self::CODE_FRAN_RESENT)->status, 'the new code of a resent invitation');
        $this->withdrawDanas();
        $this->assertSame(403, $this->visit('/account/register?' . $dana . self::CODE_DANA)->status, 'a withdrawn invitation');
        $this->putBack(false);

        $bob = $this->visit('/account/register?' . $dana . self::CODE_DANA, $this->bobsSession());
        $this->assertSame(302, $bob->status, 'a member with a valid code is sent home');
        $this->assertSame($this->baseUrl(), $bob->header('Location'));
        $path = '/account/register?' . $dana . self::CODE_DANA;
        $this->assertSame(403, $this->site()->request('GET', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path))->status, 'a signed request with a valid code');
    }

    /** An open site that made the account wrongly (an administrator, an unnormalised handle), left the browser signed out, or followed a Referer off the site. */
    public function testRegisteringOnASiteOpenToRegistration(): void
    {
        $this->seedRegistration();
        [$answer, $cookie] = $this->post(self::dana());
        $this->assertSame(302, $answer->status);
        $this->assertSame($this->baseUrl(), $answer->header('Location'));
        $this->assertSame(['handle' => 'dana', 'email' => 'dana@example.test', 'title' => 'Dana Newcomer', 'admin' => false], $this->accountOf('dana'), 'registering never makes an administrator');
        $this->assertSame('dana', $this->whoIs($cookie), 'the browser is signed in as the new account');
        $this->assertSame(403, $this->site()->request('GET', '/admin/', ['Cookie' => $cookie])->status, 'which is no administrator');

        $this->putBack(true);
        $this->assertSame(302, $this->register(['handle' => ' DaNa ', 'name' => '', 'email' => ' dana@example.test ', 'password' => ' ' . self::NEW_PASSWORD . ' ', 'password2' => self::NEW_PASSWORD])->status);
        $this->assertSame(['handle' => 'dana', 'email' => 'dana@example.test', 'title' => 'dana', 'admin' => false], $this->accountOf('dana'), 'the handle is lower case and trimmed, an empty name is the handle');

        // a code is checked on an open site too, because it may make an administrator: one that is no invitation is refused, not ignored
        $this->putBack(true);
        $this->assertSame(403, $this->register(self::dana() + ['code' => 'not an invitation'])->status, 'a code that is no invitation');
        $this->assertSame([], $this->accountOf('dana'), 'a code that is no invitation registers nobody on an open site');
        $this->assertSame(302, $this->register(self::dana() + ['code' => self::CODE_DANA])->status, 'an invitation on an open site');
        $this->assertNotSame([], $this->accountOf('dana'), 'an invitation that is right registers on an open site');
        $this->assertFalse($this->invitationFor('dana@example.test'), 'and is used up');

        $this->putBack(true);
        $json = $this->register(self::dana(), ['path' => '/account/register?_t=json']);
        $this->assertSame(302, $json->status, 'JSON');
        $this->assertSame($this->baseUrl() . '?_t=json', $json->header('Location'), 'JSON keeps its type');
        $this->assertNotSame([], $this->accountOf('dana'), 'JSON');

        // the new member is sent to the home page whatever the Referer says
        foreach (['no Referer' => ['referer' => false], 'another site\'s Referer' => ['referer' => false, 'headers' => ['Referer' => 'https://evil.example/steal']]] as $case => $options) {
            $this->putBack(true);
            $answer = $this->register(self::dana(), $options);
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame($this->baseUrl(), $answer->header('Location'), $case);
        }
    }

    /** A field the page should refuse (a taken handle or address, a blocked address, a weak password) that made an account, or a valid one it refused. */
    public function testRegistrationsTheSiteRefuses(): void
    {
        $this->seedRegistration();
        $cases = [
            'mismatched passwords' => [['password2' => 'another-passphrase-1'], false],
            'a taken handle' => [['handle' => 'bob'], false],
            'a taken handle in other letters' => [['handle' => 'BOB'], false],
            'a taken handle padded' => [['handle' => ' bob '], false],
            'a taken address' => [['email' => 'bob@example.com'], false],
            'a taken address in other letters' => [['email' => 'BOB@Example.com'], false],
            'a taken handle and address' => [['handle' => 'bob', 'email' => 'bob@example.com'], false],
            'a blocked address' => [['email' => 'blocked@example.test'], false],
            'a blocked address in other letters' => [['email' => 'Blocked@Example.test'], false],
            'a handle that is not valid' => [['handle' => 'not valid!'], false],
            'a handle with a slash' => [['handle' => 'da/na'], false],
            'a handle with a dot' => [['handle' => 'da.na'], false],
            'a handle of 33' => [['handle' => str_repeat('d', 33)], false],
            'a handle of 32' => [['handle' => str_repeat('d', 32)], true],
            'an empty handle' => [['handle' => ''], false],
            'spaces for a handle' => [['handle' => '   '], false],
            'an address that is not valid' => [['email' => 'not-an-address'], false],
            'an empty address' => [['email' => ''], false],
            'no handle and no address' => [['handle' => '', 'email' => ''], false],
            'a password of nine' => [['password' => 'nine-char', 'password2' => 'nine-char'], false],
            'a password of ten' => [['password' => 'ten-chars!', 'password2' => 'ten-chars!'], true],
            'empty passwords' => [['password' => '', 'password2' => ''], false],
            'blank passwords' => [['password' => '            ', 'password2' => '            '], false],
            'no second password' => [['password2' => ''], false],
            'no name' => [['name' => ''], true],
            'every fault at once' => [['handle' => 'bob/!', 'email' => 'bob@example.com', 'password' => 'x', 'password2' => 'y'], false],
        ];
        foreach ($cases as $case => [$changed, $accepted]) {
            $this->putBack(true);
            $before = $this->handles();
            $fields = $changed + self::dana();
            $answer = $this->register($fields);
            $made = array_values(array_diff($this->handles(), $before)) !== [];
            $this->assertSame($accepted, $made, $case . ($accepted ? ' makes an account' : ' makes no account'));
            $this->assertSame($accepted ? 302 : 400, $answer->status, $case);
            if (!$accepted) {
                $this->assertNull($answer->header('Location'), $case . ': the form again, in the answer');
                foreach (['password', 'password2'] as $field) {
                    if (strlen(trim($fields[$field])) >= 8) {
                        $this->assertStringNotContainsString($fields[$field], $answer->body, $case . ': the ' . $field . ' typed is not printed back');
                    }
                }
            }
        }
        $this->putBack(true);
        $this->assertSame(400, $this->register(['password2' => 'another-passphrase-1'] + self::dana(), ['path' => '/account/register?_t=json'])->status, 'mismatched passwords, as JSON');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles());
    }

    /** A POST that is no form (no token, a wrong one, a signed request, a malformed Host, another method) that made an account. */
    public function testPostsThatAreNoFormRegisterNobody(): void
    {
        $this->seedRegistration();
        $home = $this->baseUrl();
        $refused = [
            'no token' => [self::dana(), ['token' => false], $home],
            'a token that is not the session\'s' => [['__bTk' => str_repeat('a', 64)] + self::dana(), ['token' => false], $home],
            'a token that is a list' => [['__bTk' => ['x']] + self::dana(), ['token' => false], $home],
            'no token, as JSON' => [self::dana(), ['token' => false, 'path' => '/account/register?_t=json'], $home . '?_t=json'],
        ];
        foreach ($refused as $case => [$fields, $options, $to]) {
            $answer = $this->register($fields, $options);
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame($to, $answer->header('Location'), $case);
            $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), $case . ' registers nobody');
        }

        // a script's POST is not redirected: a refusal is the form's 400, no token the site's 403 page, a valid one a 200 that registers
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->assertSame(400, $this->register(['email' => 'not-an-address'] + self::dana(), ['headers' => $xhr])->status, 'a script\'s refused POST');
        $noToken = $this->register(self::dana(), ['headers' => $xhr, 'token' => false]);
        $this->assertSame(403, $noToken->status, 'a script\'s POST with no token');
        $this->assertNull($noToken->header('Location'));
        $this->assertStringContainsString('</html>', $noToken->body, 'the site\'s 403 page, not an empty answer that looks like success');
        $this->assertStringContainsString('idno-account-shell', $noToken->body, 'drawn as every refusal of an /account page is');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), 'no script\'s refused POST registered anybody');
        $this->assertSame(200, $this->register(self::dana(), ['headers' => $xhr])->status, 'a script\'s valid POST');
        $this->assertNotSame([], $this->accountOf('dana'), 'registers as any other');
        $this->putBack(true);

        foreach (['/account/register', '/account/register?_t=json'] as $path) {
            $this->assertSame(403, $this->site()->request('POST', $path, self::signedHeadersFor('bob', self::KEY_BOB, $path), self::dana())->status, 'signed: ' . $path);
        }
        [$cookie, $token] = $this->visitorSession();
        $this->assertSame(400, $this->site()->request('POST', '/account/register', ['Cookie' => $cookie, 'Host' => 'bad host!'], ['__bTk' => $token] + self::dana())->status, 'a malformed Host');
        $x = ['name' => 'x'] + self::dana();
        foreach (['PUT', 'DELETE'] as $method) {
            foreach (['' => [], ' with a token' => ['Cookie' => $cookie]] as $with => $headers) {
                $answer = $this->site()->request($method, '/account/register' . ($with === '' ? '' : '?__bTk=' . $token), $headers, $x);
                $this->assertSame(404, $answer->status, $method . $with);
                $this->assertNull($answer->header('Location'), $method . $with);
            }
        }
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), 'none of them registered anybody');
    }

    /** An invitation that registered somebody it was not for, was spent by a refusal, or stayed usable after it was used. */
    public function testRegisteringByInvitation(): void
    {
        $this->seedRegistration(false);
        $refused = [
            'no code' => [self::dana(), []],
            'a wrong code' => [self::dana() + ['code' => 'ffffffffffffffffffffffffffffffff'], []],
            'the code of another address' => [self::dana() + ['code' => self::CODE_ERIN], []],
            'a code and no address' => [['email' => ''] + self::dana() + ['code' => self::CODE_DANA], []],
            'no code, as JSON' => [self::dana(), ['path' => '/account/register?_t=json']],
            'an expired code' => [['email' => 'fran@example.test', 'handle' => 'fran'] + self::dana() + ['code' => self::CODE_FRAN], []],
        ];
        foreach ($refused as $case => [$fields, $options]) {
            $this->assertSame(403, $this->register($fields, $options)->status, $case);
        }
        $noToken = $this->register(self::dana() + ['code' => self::CODE_DANA], ['token' => false]);
        $this->assertSame(302, $noToken->status, 'a valid code with no token');
        $this->assertSame($this->baseUrl(), $noToken->header('Location'), 'a valid code with no token');
        // the invitation is right, the details are not
        $this->assertSame(400, $this->register(['handle' => 'bob'] + self::dana() + ['code' => self::CODE_DANA])->status, 'a valid code, a taken handle');
        $this->assertSame(400, $this->register(['password2' => 'another-passphrase-1'] + self::dana() + ['code' => self::CODE_DANA])->status, 'a valid code, mismatched passwords');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), 'none of them registered anybody');
        $this->assertTrue($this->invitationFor('dana@example.test'), 'and a refusal leaves the invitation');
        $this->assertTrue($this->invitationFor('fran@example.test'), 'even an expired one');

        // an invitation that was sent again: its old code is refused and its new one registers
        $this->resendFrans();
        $this->assertSame(403, $this->register(['email' => 'fran@example.test', 'handle' => 'fran'] + self::dana() + ['code' => self::CODE_FRAN])->status, 'the old code of a resent invitation');
        $this->assertSame([], $this->accountOf('fran'), 'registers nobody');
        $this->assertSame(302, $this->register(['email' => 'fran@example.test', 'handle' => 'fran'] + self::dana() + ['code' => self::CODE_FRAN_RESENT])->status, 'the new code');
        $this->assertSame(['handle' => 'fran', 'email' => 'fran@example.test', 'title' => 'Dana Newcomer', 'admin' => false], $this->accountOf('fran'));
        $this->putBack(false);

        // the invitation is right: the account is made, the invitation is gone and its code is of no use again
        [$answer, $cookie] = $this->post(self::dana() + ['code' => self::CODE_DANA]);
        $this->assertSame(302, $answer->status);
        $this->assertSame($this->baseUrl(), $answer->header('Location'));
        $this->assertSame('dana', $this->whoIs($cookie));
        $this->assertSame(['handle' => 'dana', 'email' => 'dana@example.test', 'title' => 'Dana Newcomer', 'admin' => false], $this->accountOf('dana'));
        $this->assertFalse($this->invitationFor('dana@example.test'), 'the invitation is used up');
        $this->assertTrue($this->invitationFor('erin@example.test'), 'and only that one');
        $this->assertSame(403, $this->visit('/account/register?email=dana%40example.test&code=' . self::CODE_DANA)->status, 'the form of a used code');
        $this->assertSame(403, $this->register(['handle' => 'dana2'] + self::dana() + ['code' => self::CODE_DANA])->status, 'the POST of a used code');
        $this->assertSame(['ada', 'bob', 'carol', 'dana'], $this->handles());

        // an invitation for an address the blocklist holds registers nobody, and stays
        $this->putBack(false);
        $this->assertTrue($this->runInSite('$i = new \Idno\Entities\Invitation(); $i->_id = "00000000000040008000000000000103"; $i->email = "blocked@example.test"; $i->code = ' . $this->literal(self::CODE_DANA) . '; $i->created = (int) strtotime("2026-03-01 12:00:00 UTC"); $i->save(true); return true;'), 'the invitation is seeded');
        $this->assertSame(400, $this->register(['email' => 'blocked@example.test'] + self::dana() + ['code' => self::CODE_DANA])->status, 'a blocked address\'s invitation');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles());
        $this->assertTrue($this->invitationFor('blocked@example.test'), 'and its invitation stays');
    }

    /** A member or an administrator who posts the form making a second account, or losing their own session to it. */
    public function testRegisteringWhileSignedInMakesNoAccountAndKeepsTheSession(): void
    {
        $this->seedRegistration();
        $cases = [
            'Bob' => ['bob', self::dana(), true],
            'Bob, with a refused form' => ['bob', ['email' => 'not-an-address'] + self::dana(), true],
            'Bob, with no token' => ['bob', self::dana(), false],
            'Ada, the administrator' => ['ada', self::dana(), true],
        ];
        foreach ($cases as $case => [$handle, $fields, $token]) {
            $cookie = $this->loginCookie($handle, self::PASSWORD);
            [$answer, $after] = $this->post($fields, ['cookie' => $cookie, 'token' => $token]);
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame($this->baseUrl(), $answer->header('Location'), $case . ' is sent home');
            $this->assertSame([], $this->accountOf('dana'), $case . ': no account is made');
            $this->assertSame($handle, $this->whoIs($after), $case . ': the browser is still theirs');
        }
    }

    /** A registration that left the visitor's old session id in use, or stored a password other than the one typed, or printed a name as markup. */
    public function testWhatARegisteredAccountCanDo(): void
    {
        $this->seedRegistration();
        // registering starts a new session: another id and another form token, and the browser's old session is nobody's
        [$cookie, $token] = $this->visitorSession();
        $post = $this->site()->request('POST', '/account/register', ['Cookie' => $cookie, 'Referer' => $this->baseUrl() . 'account/register'], ['__bTk' => $token] + self::dana());
        $this->assertSame(302, $post->status);
        $new = self::sessionCookieOrNull($post);
        $this->assertNotNull($new, 'the answer sets a session cookie');
        $this->assertNotSame($cookie, $new, 'the session id is not the one the visitor had');
        $this->assertNotSame($token, $this->tokenWith(['Cookie' => $new]), 'nor is the form token');
        $this->assertNull($this->whoIs($cookie), 'the old id is nobody\'s');
        $this->assertSame('dana', $this->whoIs($new), 'the new one is the account\'s');
        // the account signs in with the password it was made with, and with no other
        $this->assertTrue($this->canSignIn('dana', self::NEW_PASSWORD), 'the typed password signs in');
        $this->assertFalse($this->canSignIn('dana', 'another-passphrase-1'), 'another does not');
        $this->assertFalse($this->canSignIn('dana', substr(self::NEW_PASSWORD, 0, -1)), 'nor does the password less its last character');

        // a password typed with spaces around it is the trimmed one
        $this->putBack(true);
        $this->register(['password' => '  ' . self::NEW_PASSWORD . '  ', 'password2' => self::NEW_PASSWORD . ' '] + self::dana());
        $this->assertTrue($this->canSignIn('dana', self::NEW_PASSWORD), 'the stored password is the trimmed one');

        // a password over 72 bytes
        $this->putBack(true);
        $long = str_repeat('long-passphrase-', 6);
        $this->assertSame(302, $this->register(['password' => $long, 'password2' => $long] + self::dana())->status);
        $this->assertNotSame([], $this->accountOf('dana'), 'a password of ' . strlen($long) . ' bytes is accepted');
        $this->assertTrue($this->canSignIn('dana', $long), 'and signs in');
        $this->assertFalse($this->canSignIn('dana', substr($long, 0, 72)), 'its first 72 bytes do not');

        // a name that holds markup is stored as typed and shown escaped
        $this->putBack(true);
        $this->assertSame(302, $this->register(['name' => '<b>x</b> <script>alert(1)</script>'] + self::dana())->status);
        $this->assertSame('<b>x</b> <script>alert(1)</script>', $this->accountOf('dana')['title'], 'the name is stored as typed');
        $member = $this->loginCookie('dana', self::NEW_PASSWORD);
        $pages = [
            'home' => $this->site()->request('GET', '/', ['Cookie' => $member]),
            'profile' => $this->site()->request('GET', '/profile/dana'),
            'settings' => $this->site()->request('GET', '/account/settings/', ['Cookie' => $member]),
        ];
        foreach ($pages as $page => $response) {
            $this->assertSame(200, $response->status, $page);
            $this->assertStringNotContainsString('<script>alert(1)</script>', $response->body, 'the name is escaped on the ' . $page . ' page');
            $this->assertStringNotContainsString('<b>x</b>', $response->body, 'and its markup too');
        }
    }

    /** A plugin's listener that could not refuse a password or veto a registration, or events fired for a registration that was refused earlier. */
    public function testTheEventsOfARegistration(): void
    {
        $this->seedRegistration();
        $this->mode('');
        // a registration on an open site: the strength and validation events, the new account's, and the login
        $this->register(self::dana());
        $this->assertSame(['user/password/checkstrength', 'user/register/validate:dana', 'site/newuser:dana', 'user/logon:dana'], $this->events(), 'a registration');
        $this->putBack(true);
        // refusals: how far the page got before it said no
        $refusals = [
            'a taken handle' => [['handle' => 'bob'], ['user/password/checkstrength']],
            'an invalid email address' => [['email' => 'not-an-address'], []],
            'a blocked address' => [['email' => 'blocked@example.test'], ['user/password/checkstrength']],
            'passwords that differ' => [['password2' => 'another-passphrase-1'], ['user/password/checkstrength']],
            'a short password' => [['password' => 'nine-char', 'password2' => 'nine-char'], ['user/password/checkstrength', 'user/password/checkstrength']],
        ];
        foreach ($refusals as $case => [$changed, $events]) {
            $this->register($changed + self::dana());
            $this->assertSame($events, $this->events(), $case);
        }

        // a listener that finds the password too weak, and one that vetoes the registration
        $this->mode('weak-password');
        $this->assertSame(400, $this->register(self::dana())->status, 'a weak password');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), 'a listener can refuse the password');
        $this->mode('veto-validate');
        $this->assertSame(400, $this->register(self::dana())->status, 'a veto');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), 'a listener can veto the registration');
        $this->assertSame(['user/password/checkstrength', 'user/register/validate:dana', 'user/password/checkstrength'], $this->events(), 'a listener can veto');
        $this->mode('');
    }

    /** A full site (`users/add/check` answering no) that still showed the form or registered somebody with an invitation. */
    public function testTheUserLimitIsAskedByTheFormAndByThePost(): void
    {
        $this->seedRegistration(false);
        $this->mode('deny-add');
        $this->events();
        $this->assertSame(403, $this->visit('/account/register?email=dana%40example.test&code=' . self::CODE_DANA)->status, 'the form of a full site');
        $this->assertSame(['users/add/check'], $this->events(), 'the form asks the limit');
        $this->assertSame(403, $this->register(self::dana() + ['code' => self::CODE_DANA])->status, 'the POST of a full site');
        $this->assertSame(['users/add/check'], $this->events(), 'the POST asks the limit');
        $this->assertSame([], $this->accountOf('dana'), 'a full site registers nobody, an invitation or not');
        $this->assertTrue($this->invitationFor('dana@example.test'), 'and leaves the invitation');
        $this->mode('');
    }

    /** A stored "open" setting that opened a site the boot configuration closes. */
    public function testRegistrationWhenTheBootConfigurationPinsTheSetting(): void
    {
        // the stored setting says open; the environment says closed, and wins
        $this->seedRegistration(true);
        $this->assertSame(403, $this->visit('/account/register')->status, 'the form with no code');
        $this->assertSame(200, $this->visit('/account/register?email=dana%40example.test&code=' . self::CODE_DANA)->status, 'the form of an invitation');
        $this->assertSame(403, $this->register(self::dana())->status, 'a POST with no code');
        $this->assertSame(['ada', 'bob', 'carol'], $this->handles(), 'the stored setting does not open the site');
        $this->assertSame(302, $this->register(self::dana() + ['code' => self::CODE_DANA])->status, 'a POST with an invitation');
        $this->assertNotSame([], $this->accountOf('dana'));
    }
}
