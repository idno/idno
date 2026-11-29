<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;
use Tests\Fixtures\TestMailTransportFactory;
use Tests\Support\RecordedAnswers;

/**
 * What the email settings page and the test mail answer, recorded from the legacy pages over HTTP on a site of the test's own (each save changes it):
 * the form saved (each field of it wrong, the stored password kept, replaced and removed, a user name emptied), the form as JSON, and the test mail (no
 * address, sent, a setting that is refused, a mail server that cannot be reached), each followed by the page the browser loads next, which shows what was
 * stored and the message left for it. The answers are `Tests/Characterisation/fixtures/answers/admin-mail/`, kept as the status, the headers and the
 * page's `<main>` (`RECORD_MAIN_ONLY`; the JSON form whole); each case is a literal, in the call. The viewer is `admin` (Ada). Mail goes through the
 * recording transport: nothing is sent.
 *
 * The stored mail settings are fake values (the password is `MAIL_PASSWORD`): no answer may hold it, and each is checked as it is recorded. A form token is a
 * secret of its session: no recording holds one.
 */
final class MailSettingsAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'admin-mail';

    protected const RECORD_MAIN_ONLY = true;

    private const MAIL_PASSWORD = 'not-a-real-password';

    private const USER = 'fake-mail-user';

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recordings are the legacy page's and are kept as they
     * were, and the scenario holds each answer to its recording but for what changed.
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

    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    protected function tearDown(): void
    {
        try {
            RecordingMailTransport::drain();
            parent::tearDown();
        } finally {
            RecordingMailTransport::drain();
        }
    }

    /** The mail settings the site stores: a host, a From address, a user name and a password. @param array<string, mixed> $settings */
    private function storeSettings(array $settings): void
    {
        $this->runInSite(
            '$config = \Idno\Core\Idno::site()->config();' . "\n"
            . 'foreach (json_decode(' . $this->literal(json_encode($settings, JSON_THROW_ON_ERROR)) . ', true) as $key => $value) { $config->config[$key] = $value; }' . "\n"
            . '$config->save(); return true;'
        );
    }

    private function seedMail(): void
    {
        $this->storeSettings([
            'smtp_host' => 'smtp.example.org', 'smtp_port' => 587, 'smtp_secure' => 'tls', 'from_email' => 'site@example.org', 'from_name' => 'Fixed Name',
            'reply_to_email' => '', 'smtp_username' => self::USER, 'smtp_password' => self::MAIL_PASSWORD,
        ]);
    }

    /** The stored mail password. */
    private function storedPassword(): string
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);

        return (string) ($document['smtp_password'] ?? '');
    }

    /** The form's fields, as it posts them. @return array<string, string> */
    private static function fields(): array
    {
        return [
            'from_email' => 'hello@example.net', 'from_name' => 'The Site', 'reply_to_email' => 'replies@example.net', 'smtp_host' => 'mail.example.net',
            'smtp_port' => '465', 'smtp_secure' => 'ssl', 'smtp_username' => 'saved-fake-user',
        ];
    }

    /**
     * Records one answer of the administrator and checks it holds no stored password (a recording is kept in the repository).
     *
     * @param array<string, mixed> $fields
     */
    private function recordSafely(string $case, string $method, string $path, array $fields = []): SiteResponse
    {
        $body = $method === 'POST' ? ['__bTk' => $this->tokenOf('admin')] + $fields : null;
        $answer = $this->record($case, $method, $path, [], 'admin', $body);
        $this->assertStringNotContainsString(self::MAIL_PASSWORD, $answer->body, $case . ' prints the password');
        $this->assertStringNotContainsString('not-a-real', implode("\n", $answer->lines), $case . ' has the password in a header');

        return $answer;
    }

    protected static function passes(): int
    {
        return 1;
    }

    /**
     * Each save changes the site, so a capture that is verified records each case on a site of its own: the scenario is run once, and when a capture is
     * verified a second time on a fresh site.
     */
    public function testTheEmailSettingsAreSavedAndTheTestMailIsSent(): void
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
        $this->seedMail();

        // the form as JSON: the page's variables, with neither the password nor the user name
        $json = $this->recordSafely('email-json', 'GET', '/admin/email?_t=json');
        $this->assertStringNotContainsString(self::USER, $json->body, 'the user name is no variable of the page');

        // each field that is wrong: the form is answered again at 400 with a message beside the field, and nothing is stored
        $this->recordSafely('email-save-invalid-host', 'POST', '/admin/email/', ['smtp_host' => 'https://smtp.example.org'] + self::fields());
        $this->recordSafely('email-save-invalid-port', 'POST', '/admin/email/', ['smtp_port' => '70000'] + self::fields());
        $this->recordSafely('email-save-invalid-from-required', 'POST', '/admin/email/', ['from_email' => ''] + self::fields());
        $this->recordSafely('email-save-invalid-address', 'POST', '/admin/email/', ['from_email' => 'not an address'] + self::fields());
        $this->recordSafely('email-save-invalid-name-too-long', 'POST', '/admin/email/', ['from_name' => str_repeat('n', 101)] + self::fields());
        $this->assertSame(self::MAIL_PASSWORD, $this->storedPassword());

        // saved with no password field: the stored password is kept, and the page the browser loads next says so
        $this->recordSafely('email-save', 'POST', '/admin/email/', self::fields());
        $this->recordSafely('email-save-next', 'GET', '/admin/email/');
        $this->assertSame(self::MAIL_PASSWORD, $this->storedPassword());

        // spaces only are no password: the stored one is kept
        $this->recordSafely('email-save-password-kept', 'POST', '/admin/email/', ['smtp_password' => '   '] + self::fields());
        $this->assertSame(self::MAIL_PASSWORD, $this->storedPassword());

        // a typed password replaces it (and is printed nowhere: the answer is a redirect and the next page is `Saved`)
        $replaced = $this->site()->request('POST', '/admin/email/', $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin'), 'smtp_password' => 'another-fake-password'] + self::fields());
        $this->assertRecordedAnswer(static::GROUP, 'email-save-password-replaced', $replaced);
        $next = $this->recordSafely('email-save-password-replaced-next', 'GET', '/admin/email/');
        $this->assertStringNotContainsString('another-fake-password', $next->body);
        $this->assertSame('another-fake-password', $this->storedPassword());

        // asking to remove it clears it
        $this->recordSafely('email-save-password-removed', 'POST', '/admin/email/', ['smtp_password' => '', 'smtp_password_remove' => '1'] + self::fields());
        $this->recordSafely('email-save-password-removed-next', 'GET', '/admin/email/');
        $this->assertSame('', $this->storedPassword());

        // a password stored again, then a form with no user name: the password goes with the user name
        $this->seedMail();
        $this->recordSafely('email-save-no-username', 'POST', '/admin/email/', ['smtp_username' => ''] + self::fields());
        $this->recordSafely('email-save-no-username-next', 'GET', '/admin/email/');
        $this->assertSame('', $this->storedPassword());

        // the test mail: no address, then an address (the recording transport sends nothing)
        $this->seedMail();
        $this->recordSafely('emailtest-no-address', 'POST', '/admin/emailtest/', ['to_email' => 'not an address']);
        $this->recordSafely('emailtest-no-address-next', 'GET', '/admin/email/');
        $this->recordSafely('emailtest-sent', 'POST', '/admin/emailtest/', ['to_email' => 'ada@example.net']);
        $this->recordSafely('emailtest-sent-next', 'GET', '/admin/email/');
        $this->assertCount(1, RecordingMailTransport::drain(), 'one test mail was handed to the transport');

        // a mail setting that cannot be used is named, and nothing is sent
        $this->storeSettings(['smtp_host' => 'ftp://smtp.example.org']);
        $this->recordSafely('emailtest-refused-setting', 'POST', '/admin/emailtest/', ['to_email' => 'ada@example.net']);
        $this->recordSafely('emailtest-refused-setting-next', 'GET', '/admin/email/');
        $this->assertSame([], RecordingMailTransport::drain());

        // a mail server that cannot be reached (a server of the same site that delivers to a port nothing listens on)
        $this->storeSettings(['smtp_host' => 'smtp.example.org']);
        $unreachable = new HttpSiteClient($this->startExtraServer([TestMailTransportFactory::DELIVER => '127.0.0.1:1']));
        $answer = $unreachable->request('POST', '/admin/emailtest/', $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin'), 'to_email' => 'ada@example.net']);
        $this->assertRecordedAnswer(static::GROUP, 'emailtest-connection-refused', $this->rebased($answer, $unreachable->baseUrl()));
        $next = $unreachable->request('GET', '/admin/email/', $this->asViewer('admin'));
        $this->assertRecordedAnswer(static::GROUP, 'emailtest-connection-refused-next', $this->rebased($next, $unreachable->baseUrl()));
        $this->assertStringNotContainsString(self::MAIL_PASSWORD, $next->body);
    }
}
