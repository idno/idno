<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the account pages answer where the settings-pages matrix cannot say, recorded from the legacy pages over HTTP on a site of the test's own (each save
 * changes it): the account settings saved (the name, the handle, the email address, a password, the time zone, each wrong turn of the email address and the
 * password, and the throttle on the current password), each followed by the page the browser loads next, which shows what was stored and the message left for
 * it. The answers are `Tests/Characterisation/fixtures/answers/account/`, kept as the status, the headers and the page's `<main>` (`RECORD_MAIN_ONLY`); each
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

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recordings are the legacy page's and are kept as they
     * were, and the test of each asserts the answer of the page that serves it now.
     */
    private const CHANGED = [];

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
    private function save(string $case, string $nextCase, string $viewer, array $fields): SiteResponse
    {
        $headers = ['Referer' => $this->baseUrl() . 'account/settings/'];
        $answer = $this->record($case, 'POST', '/account/settings/', $headers, $viewer, ['__bTk' => $this->tokenOf($viewer)] + $fields);
        $this->assertSame(302, $answer->status, $case);
        $this->assertNoPassword($answer, $case);
        $next = $this->record($nextCase, 'GET', '/account/settings/', [], $viewer);
        $this->assertNoPassword($next, $nextCase);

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
}
