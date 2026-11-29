<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the account pages answer where the settings-pages matrix cannot say, recorded from the legacy pages over HTTP on a site of the test's own (each save
 * changes it): the account settings saved (the name, the handle, the email address, a password, the time zone, each wrong turn of the email address and the
 * password, and the throttle on the current password), each followed by the page the browser loads next, which shows what was stored and the message left for
 * it, and the tools page's API key: given to a script that carries the session's form token, refused to one that does not, and revoked. The answers are `Tests/Characterisation/fixtures/answers/account/`, kept as the status, the headers and the page's `<main>` (`RECORD_MAIN_ONLY`); each
 * case is a literal, in the call.
 *
 * The members are Carol (`member`), who changes her own settings, and Bob (`owner`), who is locked out of his by wrong current passwords. Every password here is
 * a made-up value: no recording and no page may hold one, and each answer is checked as it is recorded. A form token is a secret of its session: no recording
 * holds one.
 */
final class AccountAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'account';

    protected const RECORD_MAIN_ONLY = true;

    private const NEW_PASSWORD = 'a-made-up-new-passphrase-77';

    private const WRONG_PASSWORD = 'not-the-current-password';

    /** Bob's API key in the tools recordings: a made-up value, which no recording may hold (the answers that carry it say `{bob-key}`). */
    /** A form token that is no session's. */
    private const WRONG_TOKEN = '0000000000000000000000000000000000000000000000000000000000000000';

    private const BOB_KEY = 'bob-made-up-api-key-for-the-tools-page';

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recordings are the legacy page's and are kept as they
     * were, and the test of each asserts the answer of the page that serves it now.
     */
    private const CHANGED = [
        'tools-key-xhr' => 'a script\'s request for the key carries the form token, and its answer is JSON sent `no-store` and `nosniff`: the one Cache-Control line the page asks for, and none of the legacy router\'s own lines for a script\'s request (the rule of every XHR GET)',
        'tools-key-xhr-no-token' => self::NO_KEY_WHY,
        'tools-key-xhr-wrong-token' => self::NO_KEY_WHY,
        'save-email-invalid-next' => 'an address that is no address is said to be refused (the legacy page dropped it without a word and only said the details were saved)',
        'tools-revoke-next' => 'the script that fetches the key adds the form token to the address with `URL.searchParams`, so a page opened with a query of its own still sends the token (the legacy script appended `?` and the token to whatever the address was)',
    ];

    private const NO_KEY_WHY = 'a script\'s request for the key with a missing or wrong form token is the site\'s 403 page, the rule of every site page (the legacy page forwarded, which a script\'s request cannot follow, so it answered an empty 200); no key is given either way';

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    protected static function passes(): int
    {
        return 1;
    }

    /** What a member changes, as the form posts it, and the page the browser loads next (each case a literal, in the call). @param array<string, string> $fields */
    private ?SiteResponse $lastNext = null;

    private function save(string $case, string $nextCase, string $viewer, array $fields): SiteResponse
    {
        $headers = ['Referer' => $this->baseUrl() . 'account/settings/'];
        $answer = $this->record($case, 'POST', '/account/settings/', $headers, $viewer, ['__bTk' => $this->tokenOf($viewer)] + $fields);
        $this->assertSame(302, $answer->status, $case);
        $this->assertNoPassword($answer, $case);
        $next = $this->record($nextCase, 'GET', '/account/settings/', [], $viewer);
        $this->assertNoPassword($next, $nextCase);
        $this->lastNext = $next;

        return $answer;
    }

    private function assertNoPassword(SiteResponse $answer, string $case): void
    {
        foreach ([self::PASSWORD, self::NEW_PASSWORD, self::WRONG_PASSWORD] as $password) {
            $this->assertStringNotContainsString($password, $answer->body, $case . ' prints a password');
            $this->assertStringNotContainsString($password, implode("\n", $answer->lines), $case . ' has a password in a header');
        }
    }

    /** A stored field of a member. */
    private function stored(string $handle, string $field): string
    {
        return (string) $this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return $u ? (string) $u->' . $field . ' : null;');
    }

    /**
     * Each save changes the site, so a capture that is verified records each case on a site of its own: the scenario runs on a second, new site and the
     * answers must be the same.
     */
    public function testTheAccountSettingsAreSavedAndTheCurrentPasswordIsAsked(): void
    {
        $this->scenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
    }

    private function scenario(): void
    {
        $this->seedPermalinkContent();
        $own = self::PASSWORD;

        // the name and the time zone alone ask for no password; the address is the stored one, as the form posts it
        $this->save('save-name', 'save-name-next', 'member', ['name' => 'Carol Renamed', 'handle' => 'carol', 'email' => 'carol@example.com', 'timezone' => '']);
        $this->assertSame('Carol Renamed', $this->stored('carol', 'title'));
        $this->save('save-timezone', 'save-timezone-next', 'member', ['name' => 'Carol Renamed', 'timezone' => 'Europe/London']);
        $this->assertSame('Europe/London', $this->stored('carol', 'timezone'));
        // nothing posted but the token (and no Referer): the member's details are saved as they are, and the time zone is emptied
        $answer = $this->record('save-nothing', 'POST', '/account/settings/', [], 'member', ['__bTk' => $this->tokenOf('member')]);
        $this->assertNoPassword($answer, 'save-nothing');
        $this->assertNoPassword($this->record('save-nothing-next', 'GET', '/account/settings/', [], 'member'), 'save-nothing-next');

        $this->save('save-handle', 'save-handle-next', 'member', ['name' => 'Carol Renamed', 'handle' => 'caroltwo']);
        $this->assertSame('caroltwo', $this->stored('caroltwo', 'handle'));

        // an email address needs the current password: none, a wrong one (each counted as a failed sign-in), then the right one
        $this->save('save-email-no-current-password', 'save-email-no-current-password-next', 'member', ['name' => 'Carol Unchanged', 'email' => 'carol-new@example.com']);
        $this->assertSame('carol@example.com', $this->stored('caroltwo', 'email'));
        $this->assertSame('Carol Renamed', $this->stored('caroltwo', 'title'), 'nothing was changed, the name included');
        $this->save('save-email-wrong-current-password', 'save-email-wrong-current-password-next', 'member', ['name' => 'Carol Unchanged', 'email' => 'carol-new@example.com', 'current_password' => self::WRONG_PASSWORD]);
        $this->assertSame('carol@example.com', $this->stored('caroltwo', 'email'));
        $this->save('save-email', 'save-email-next', 'member', ['name' => 'Carol Renamed', 'email' => 'carol-new@example.com', 'current_password' => $own]);
        $this->assertSame('carol-new@example.com', $this->stored('caroltwo', 'email'));

        // an address another member has, and one that is no address: the rest of the form is saved
        $this->save('save-email-taken', 'save-email-taken-next', 'member', ['name' => 'Carol Taken', 'email' => 'bob@example.com', 'current_password' => $own]);
        $this->assertSame('carol-new@example.com', $this->stored('caroltwo', 'email'));
        $this->assertSame('Carol Taken', $this->stored('caroltwo', 'title'));
        $this->save('save-email-invalid', 'save-email-invalid-next', 'member', ['name' => 'Carol Invalid', 'email' => 'not an address', 'current_password' => $own]);
        $this->assertStringContainsString('look like an email address', (string) $this->lastNext?->body, 'the refused address is said to be refused');
        $this->assertStringContainsString('Your details were saved.', (string) $this->lastNext?->body, 'the name was saved');
        $this->assertSame('carol-new@example.com', $this->stored('caroltwo', 'email'));

        // a password: too short, too long to store, then a good one (the session that changes it stays signed in)
        $this->save('save-password-weak', 'save-password-weak-next', 'member', ['name' => 'Carol Renamed', 'password' => 'short', 'current_password' => $own]);
        $this->save('save-password-too-long', 'save-password-too-long-next', 'member', ['name' => 'Carol Renamed', 'password' => str_repeat('a', 5000), 'current_password' => $own]);
        $this->save('save-password', 'save-password-next', 'member', ['name' => 'Carol Renamed', 'password' => self::NEW_PASSWORD, 'current_password' => $own]);

        // six wrong current passwords for Bob's address: the sixth is refused for the throttle, before his password is looked at, and the right one is
        // refused too while the account is locked
        for ($i = 0; $i < 5; $i++) {
            $this->site()->request('POST', '/account/settings/', $this->asViewer('owner', ['Referer' => $this->baseUrl() . 'account/settings/']), ['__bTk' => $this->tokenOf('owner'), 'name' => 'Bob Attempt', 'email' => 'bob-new@example.com', 'current_password' => self::WRONG_PASSWORD]);
            // the message waits for the next page the browser loads: use it up, so that the cases below show their own
            $this->site()->request('GET', '/account/settings/', $this->asViewer('owner'));
        }
        $this->save('save-throttled', 'save-throttled-next', 'owner', ['name' => 'Bob Attempt', 'email' => 'bob-new@example.com', 'current_password' => self::WRONG_PASSWORD]);
        $this->assertSame('bob@example.com', $this->stored('bob', 'email'));
        $this->save('save-throttled-right-password', 'save-throttled-right-password-next', 'owner', ['name' => 'Bob Attempt', 'email' => 'bob-new@example.com', 'current_password' => $own]);
        $this->assertSame('bob@example.com', $this->stored('bob', 'email'), 'a locked account changes nothing');
    }

    /**
     * The answer with a seeded API key replaced by a marker, in the body and in the JSON form of the body, and a form token (the page's `Link: rel="self"`
     * repeats the query that carried it) replaced by one, for the recording.
     */
    private static function withoutTheKey(SiteResponse $answer, string $token): SiteResponse
    {
        $hide = static fn (string $text): string => str_replace([self::BOB_KEY, addcslashes(self::BOB_KEY, '/'), $token, self::WRONG_TOKEN], ['{bob-key}', '{bob-key}', '{token}', '{token}'], $text);

        // a script's request is answered with `Last-Modified: <now>`: marked, as the time of the request
        $date = strtotime((string) $answer->header('Date'));
        $mark = static function (string $value) use ($date): string {
            $at = strtotime($value);

            return $date !== false && $at !== false && abs($at - $date) <= 10 ? '<the time of the request>' : $value;
        };
        $headers = [];
        foreach ($answer->headers as $name => $value) {
            $headers[$name] = strcasecmp((string) $name, 'last-modified') === 0 ? $mark((string) $value) : $hide((string) $value);
        }
        $lines = [];
        foreach ($answer->lines as $line) {
            $lines[] = preg_match('/^last-modified:\s*(.*)$/i', $line, $m) === 1 ? 'Last-Modified: ' . $mark($m[1]) : $hide($line);
        }

        return new SiteResponse($answer->status, $headers, $hide($answer->body), $lines);
    }

    /**
     * A member who asks for the API key by script (the tools page's click) is given it only with the session's form token, and revoking it makes a new,
     * random key. The key is a credential: no recording and no page holds it, and the answer that carries it is recorded with a marker in its place.
     */
    public function testTheApiKeyIsGivenOnlyToAScriptWithTheFormTokenAndCanBeRevoked(): void
    {
        $this->toolsScenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->toolsScenario();
        }
    }

    private function toolsScenario(): void
    {
        $this->seedPermalinkContent();
        $this->runInSite('$u = \Idno\Entities\User::getByHandle(\'bob\'); $u->apikey = ' . $this->literal(self::BOB_KEY) . '; return $u->save(true);');
        $script = ['X-Requested-With' => 'XMLHttpRequest'];
        $token = $this->tokenOf('owner');

        $answer = $this->record('tools-key-xhr', 'GET', '/account/settings/tools/?__bTk=' . $token, $script, 'owner', null, static fn (SiteResponse $r): SiteResponse => self::withoutTheKey($r, $token));
        $this->assertSame(200, $answer->status);
        $this->assertSame(self::BOB_KEY, json_decode($answer->body, true), 'a script that carries the form token is given the key');
        $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'));
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'));
        $this->assertSame(['private, no-store'], $answer->lines('cache-control'), 'the key is never cached');

        // no token, and a wrong one: the key is not given
        foreach (['tools-key-xhr-no-token' => '', 'tools-key-xhr-wrong-token' => '?__bTk=' . self::WRONG_TOKEN] as $case => $query) {
            $answer = $this->record($case, 'GET', '/account/settings/tools/' . $query, $script, 'owner', null, static fn (SiteResponse $r): SiteResponse => self::withoutTheKey($r, $token));
            $this->assertSame(403, $answer->status, $case);
            $this->assertStringNotContainsString(self::BOB_KEY, $answer->body, $case . ' gives the key');
            $this->assertStringNotContainsString(self::BOB_KEY, implode("\n", $answer->lines), $case . ' gives the key in a header');
        }

        // a recording that held the key would give it to whoever reads the repository
        foreach (glob(__DIR__ . '/fixtures/answers/account/tools-*.txt') ?: [] as $file) {
            $this->assertStringNotContainsString(self::BOB_KEY, (string) file_get_contents($file), basename($file) . ' holds the API key');
        }

        // the page itself holds no key, however it is asked for
        $page = $this->site()->request('GET', '/account/settings/tools/', $this->asViewer('owner'));
        $this->assertSame(200, $page->status);
        $this->assertStringNotContainsString(self::BOB_KEY, $page->body, 'the tools page prints the API key');

        $revoke = $this->record('tools-revoke', 'POST', '/account/settings/tools/', ['Referer' => $this->baseUrl() . 'account/settings/tools/'], 'owner', ['__bTk' => $token, '_method' => 'revoke']);
        $this->assertSame(302, $revoke->status);
        $next = $this->record('tools-revoke-next', 'GET', '/account/settings/tools/', [], 'owner');
        $this->assertStringContainsString('searchParams.set', $next->body, 'the key script adds the token to the address as a parameter, whatever query the page was opened with');
        $fresh = (string) $this->stored('bob', 'apikey');
        $this->assertNotSame('', $fresh, 'revoking makes a new key');
        $this->assertNotSame(self::BOB_KEY, $fresh, 'revoking replaces the key');
        $this->assertSame($fresh, json_decode($this->site()->request('GET', '/account/settings/tools/?__bTk=' . $token, $this->asViewer('owner', $script))->body, true), 'the script is given the new key');
    }
}
