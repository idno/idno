<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;

/**
 * What the email settings form (`/admin/email/`) and the test mail (`/admin/emailtest/`) refuse, over HTTP on a site of the test's own (a save changes
 * it). The password kept, replaced and removed, a host with a scheme, and what the test mail reports are `Tests\Mail\AdminEmailSettingsTest`'s and
 * `Tests\Mail\AdminEmailTestPageTest`'s; how the password goes with the user name is `Tests\Unit\Http\Controller\Admin\MailSettingsControllerTest`'s.
 * Mail goes through the recording transport: nothing is sent.
 *
 * The stored mail settings are made-up values (the password is `MAIL_PASSWORD`): no answer may hold it.
 */
final class MailSettingsSaveTest extends PermalinkSiteCase
{
    private const MAIL_PASSWORD = 'not-a-real-password';

    /** Says the site needs no posts of Bob's content types, so it is seeded faster. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** Empties the log of mails the test transport recorded. */
    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    /** Empties the recorded mail log again and runs the parent's tear down. */
    protected function tearDown(): void
    {
        try {
            RecordingMailTransport::drain();
            parent::tearDown();
        } finally {
            RecordingMailTransport::drain();
        }
    }

    /** Stores made-up SMTP settings (with the test password) in the site's configuration for the test to start from. */
    private function seedMail(): void
    {
        $settings = [
            'smtp_host' => 'smtp.example.org', 'smtp_port' => 587, 'smtp_secure' => 'tls', 'from_email' => 'site@example.org', 'from_name' => 'Fixed Name',
            'reply_to_email' => '', 'smtp_username' => 'fake-mail-user', 'smtp_password' => self::MAIL_PASSWORD,
        ];
        $this->assertTrue($this->runInSite(
            '$config = \Idno\Core\Idno::site()->config();' . "\n"
            . 'foreach (json_decode(' . $this->literal(json_encode($settings, JSON_THROW_ON_ERROR)) . ', true) as $key => $value) { $config->config[$key] = $value; }' . "\n"
            . '$config->save(); return true;'
        ), 'the mail settings are seeded');
    }

    /** The mail settings as stored. @return array<string, mixed> */
    private function storedMail(): array
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);

        return array_intersect_key($document, array_flip(['smtp_host', 'smtp_port', 'smtp_secure', 'from_email', 'from_name', 'reply_to_email', 'smtp_username', 'smtp_password']));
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
     * Each field with a value the site cannot use is refused: the form is drawn again at 400 with that field marked, and nothing is stored. Catches: a port
     * no server listens on, a From address that is missing or no address, or a name too long for a mail header saved, and every mail lost afterwards.
     */
    public function testAFieldWithAValueTheSiteCannotUseIsMarkedAndNothingIsStored(): void
    {
        $this->seedPermalinkContent();
        $this->seedMail();
        $before = $this->storedMail();

        foreach ([
            'a port above the last' => ['smtp_port', '70000'],
            'no From address' => ['from_email', ''],
            'a From address that is none' => ['from_email', 'not an address'],
            'a From name too long' => ['from_name', str_repeat('n', 101)],
        ] as $case => [$field, $value]) {
            $answer = $this->site()->request('POST', '/admin/email/', $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin'), $field => $value] + self::fields());
            $this->assertSame(400, $answer->status, $case);
            $this->assertStringContainsString('id="error-' . $field . '"', $answer->body, $case . ': the field is marked');
            $this->assertSame(1, substr_count($answer->body, 'id="error-'), $case . ': only that field is marked');
            $this->assertStringNotContainsString(self::MAIL_PASSWORD, $answer->body, $case . ' prints the password');
            $this->assertSame($before, $this->storedMail(), $case . ': nothing was stored');
        }
    }

    /**
     * Only an administrator's browser session saves the mail settings or sends a test mail: a member with a valid form token and a signed request of the
     * administrator (an API key is never an administrator) are refused, nothing is stored and no mail is sent. Catches: a member pointing the site's mail
     * at their own server, or using the site to send mail.
     */
    public function testNoOneButAnAdministratorsSessionSavesTheMailSettingsOrSendsATestMail(): void
    {
        $this->seedPermalinkContent();
        $this->seedMail();
        $before = $this->storedMail();
        $adaKey = $this->storedKeyOf('ada');

        foreach (['/admin/email/' => self::fields() + ['smtp_password' => 'taken-over'], '/admin/emailtest/' => ['to_email' => 'someone@example.net']] as $path => $fields) {
            $member = $this->site()->request('POST', $path, $this->asViewer('member'), ['__bTk' => $this->tokenOf('member')] + $fields);
            $signed = $this->site()->request('POST', $path, self::signedHeadersFor('ada', $adaKey, $path), $fields);

            $this->assertSame(403, $member->status, $path . ': a member');
            $this->assertSame(403, $signed->status, $path . ': a signed request of the administrator');
            foreach ([$member, $signed] as $answer) {
                $this->assertStringNotContainsString(self::MAIL_PASSWORD, $answer->body, $path . ' prints the password');
            }
        }
        $this->assertSame($before, $this->storedMail(), 'nothing was stored');
        $this->assertSame([], RecordingMailTransport::drain(), 'no mail was sent');
    }
}
