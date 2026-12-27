<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Idno\Core\Event;
use Idno\Core\Idno;
use Idno\Entities\Invitation;
use Idno\Entities\User;
use Tests\Fixtures\RecordingMailTransport;
use Tests\IdnoTestCase;

/**
 * The mails the site sends, pinned by what each one carries: who it goes to, its From and Reply-To,
 * its subject, the HTML part inside the email shell, the plain text part and the link a recipient
 * needs. Each mail is built the way its call site builds it and caught through the email/send event,
 * which receives the message; capture() is the only code that knows which mail library the message
 * belongs to.
 */
final class MailFlowsTest extends CharacterisationTestCase
{
    use \Tests\Support\LogsIn;

    private static bool $listening = false;

    /** @var list<array<string, mixed>> */
    private static array $caught = [];

    private string $errorLog = '';
    private string $previousErrorLog = '';

    /** @var array<string, mixed> */
    private array $savedSettings = [];

    private const SETTINGS = ['smtp_host', 'smtp_port', 'smtp_username', 'smtp_password', 'smtp_secure', 'from_email', 'title', 'oops_notify'];

    /** Sends mail to the recording transport with fixed settings, catches each mail sent, and keeps the settings and error log to put back. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'idno-mail-log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);

        $config = Idno::site()->config();
        foreach (self::SETTINGS as $key) {
            $this->savedSettings[$key] = $config->config[$key] ?? null;
        }
        // Nothing is delivered: the test container's transport records each mail (and the mails are
        // also caught in the email/send event).
        $config->config['smtp_host'] = '127.0.0.1';
        $config->config['smtp_port'] = 9;
        $config->config['smtp_username'] = '';
        $config->config['smtp_password'] = '';
        $config->config['smtp_secure'] = '';
        $config->config['from_email'] = 'site@example.com';
        $config->config['title'] = 'Pinned Site';
        $config->config['oops_notify'] = '';

        self::$caught = [];
        RecordingMailTransport::drain();
        if (!self::$listening) {
            self::$listening = true;
            Idno::site()->events()->addListener('email/send', static function (Event $event): void {
                self::$caught[] = self::capture($event->response());
            }, 1000);
        }
    }

    /** Puts back the settings, the error log and the recording transport. */
    protected function tearDown(): void
    {
        $config = Idno::site()->config();
        foreach ($this->savedSettings as $key => $value) {
            if ($value === null) {
                unset($config->config[$key]);
            } else {
                $config->config[$key] = $value;
            }
        }
        RecordingMailTransport::drain();
        ini_set('error_log', $this->previousErrorLog);
        @unlink($this->errorLog);
        parent::tearDown();
    }

    /**
     * What a mail carries, whatever library built it.
     *
     * @param mixed $message The mail as the email/send event gives it.
     *
     * @return array<string, mixed> The recipients, sender, reply-to, subject, HTML body and text body of the mail.
     */
    private static function capture(mixed $message): array
    {
        $addresses = static fn (array $list): array => array_map(
            static fn (\Symfony\Component\Mime\Address $a): array => [$a->getAddress(), $a->getName()],
            $list
        );

        return [
            'to' => $addresses($message->getTo()),
            'from' => $addresses($message->getFrom()),
            'replyTo' => $addresses($message->getReplyTo()),
            'subject' => (string) $message->getSubject(),
            'html' => (string) $message->getHtmlBody(),
            'text' => (string) $message->getTextBody(),
        ];
    }

    /**
     * The mail the test caught, after checking that exactly one was sent.
     *
     * @return array<string, mixed> What `capture()` made of it.
     */
    private function theOneMail(): array
    {
        $this->assertCount(1, self::$caught);

        return self::$caught[0];
    }

    /** Checks that a mail was wrapped in the HTML shell and has a text part with no markup. */
    private function assertWrappedInTheShellWithATextPart(array $mail): void
    {
        $this->assertStringContainsString('<html lang="en', $mail['html']);
        $this->assertStringContainsString('<!DOCTYPE html', $mail['html']);
        $this->assertNotSame('', $mail['text']);
        $this->assertStringNotContainsString('<html', $mail['text']);
    }

    /**
     * A site configured at https whose reset is asked for over plain http must mail an https link: the scheme of a mail link is the configured
     * address's, not the request's (a stranger who asks for a reset over http would otherwise make the reset code travel in the clear when
     * the member clicks it).
     */
    public function testALinkInAMailIsBuiltFromTheConfiguredAddressWhateverRequestAskedForTheMail(): void
    {
        $config = Idno::site()->config();
        $saved = [$config->url, $config->ini_config['url'] ?? null, $_SERVER['REQUEST_METHOD'] ?? null, $_SERVER['HTTPS'] ?? null, $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null];
        $config->url = 'https://configured.example/';
        $config->ini_config['url'] = 'https://configured.example/';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        try {
            $mail = \Idno\Core\Email::drawMail('account/password', ['email' => 'someone@example.net', 'code' => 'code-1234']);
        } finally {
            $config->url = $saved[0];
            if ($saved[1] === null) {
                unset($config->ini_config['url']);
            } else {
                $config->ini_config['url'] = $saved[1];
            }
            foreach (['REQUEST_METHOD' => $saved[2], 'HTTPS' => $saved[3], 'HTTP_X_FORWARDED_PROTO' => $saved[4]] as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
        }

        $this->assertStringContainsString('href="https://configured.example/account/password/reset/?email=someone%40example.net&amp;code=code-1234"', $mail['html']);
        $this->assertStringContainsString('https://configured.example/account/password/reset/?email=someone%40example.net&code=code-1234', $mail['text']);
        $this->assertStringNotContainsString('http://configured.example', $mail['html'] . $mail['text']);
    }

    public function testThePasswordResetMail(): void
    {
        // As LegacyPasswordResets::mailCode() builds it.
        $address = 'someone@example.net';
        $code = 'code-1234';
        $email = new \Idno\Core\Email();
        $email->addTo($address);
        $email->setBodyFromTemplate('account/password', ['email' => $address, 'code' => $code]);
        $email->send();

        $mail = $this->theOneMail();
        $this->assertSame([[$address, '']], $mail['to']);
        $this->assertSame([['site@example.com', 'Pinned Site']], $mail['from']);
        $this->assertSame([], $mail['replyTo']);
        $this->assertStringContainsString('Pinned Site', $mail['subject'], 'the template names the subject');
        $this->assertWrappedInTheShellWithATextPart($mail);
        $link = Idno::site()->config()->getDisplayURL() . 'account/password/reset/?email=' . urlencode($address) . '&code=' . urlencode($code);
        $this->assertStringContainsString('href="' . htmlspecialchars($link) . '"', $mail['html']);
        $this->assertStringContainsString($link, $mail['text']);
    }

    public function testTheInvitation(): void
    {
        $admin = $this->admin();
        $previous = $this->swapUser($admin);
        $invitation = new Invitation();
        try {
            $invitation->sendToEmail('invitee@example.org', 'inviter@example.com');
        } finally {
            $this->swapUser($previous);
            $invitation->delete();
        }

        $mail = $this->theOneMail();
        $this->assertSame([['invitee@example.org', '']], $mail['to']);
        $this->assertSame([['site@example.com', 'Pinned Site']], $mail['from']);
        $this->assertSame([['inviter@example.com', '']], $mail['replyTo']);
        $this->assertSame("You've been invited to join Pinned Site", $mail['subject']);
        $this->assertWrappedInTheShellWithATextPart($mail);
        $this->assertStringContainsString('code=' . urlencode((string) $invitation->code), $mail['html']);
        $this->assertStringContainsString('code=' . urlencode((string) $invitation->code), $mail['text']);
        $this->assertStringContainsString($admin->getTitle(), $mail['html']);
    }

    public function testTheAdminTestMail(): void
    {
        // As Idno\Legacy\LegacyMailSettings::sendTest() builds it.
        $message = new \Idno\Core\Email();
        $message->addTo('admin@example.net');
        $message->setBodyFromTemplate('admin/emailtest');
        $message->send();

        $mail = $this->theOneMail();
        $this->assertSame([['admin@example.net', '']], $mail['to']);
        $this->assertSame([['site@example.com', 'Pinned Site']], $mail['from']);
        $this->assertSame([], $mail['replyTo']);
        $this->assertStringContainsString('Pinned Site', $mail['subject']);
        $this->assertWrappedInTheShellWithATextPart($mail);
    }

    public function testOopsAlert(): void
    {
        Idno::site()->config()->config['oops_notify'] = 'ops@example.net';
        $_SERVER['QUERY_STRING'] = 'page=2&access_token=tok-5c1d9e';
        $_SERVER['HTTP_REFERER'] = 'https://other.example/p?a=1&access.token=tok-7f3a21';
        try {
            \Idno\Core\Logging::oopsAlert('Something broke', 'Oh no');
        } finally {
            unset($_SERVER['QUERY_STRING'], $_SERVER['HTTP_REFERER']);
        }

        $mail = $this->theOneMail();
        $this->assertSame([['ops@example.net', '']], $mail['to']);
        $this->assertSame([['site@example.com', 'Pinned Site']], $mail['from']);
        $this->assertSame([], $mail['replyTo']);
        $this->assertStringContainsString('Oh no', $mail['subject']);
        $this->assertStringContainsString(Idno::site()->config()->host, $mail['subject']);
        $this->assertWrappedInTheShellWithATextPart($mail);
        $this->assertStringContainsString('Something broke', $mail['html']);
        $this->assertStringContainsString('Something broke', $mail['text']);
        $this->assertStringContainsString('page=2&amp;access_token=[redacted]', $mail['html']);
        $this->assertStringNotContainsString('tok-5c1d9e', $mail['html'] . $mail['text'], 'an access token in the query string is not mailed');
        $this->assertStringContainsString('access.token=[redacted]', $mail['html']);
        $this->assertStringNotContainsString('tok-7f3a21', $mail['html'] . $mail['text'], 'an access token in the referrer is not mailed');
    }

    /**
     * The web server is another process than this one: its mail reaches the recorder, and
     * /_test/mail/log, all the same. The password reset form is public; its token and session come
     * from the page that draws it.
     */
    public function testThePasswordResetSentByTheWebServerIsRecordedAndReadOverHttp(): void
    {
        $this->assertSame([], $this->site()->request('GET', '_test/mail/log')->json());

        // The web server reads the stored settings: it needs a sender.
        $config = Idno::site()->config();
        $config->config['from_email'] = 'site@example.com';
        $config->config['title'] = 'Pinned Site';
        $config->save();
        try {
            $form = $this->site()->request('GET', 'account/password/');
            $this->assertSame(200, $form->status);
            $cookie = explode(';', (string) $form->header('Set-Cookie'))[0];

            $user = $this->user();
            $response = $this->site()->request('POST', 'account/password/', ['Cookie' => $cookie], [
                'email' => $user->email,
            ] + self::formToken($form->body, 'account/password'));
            $this->assertSame(302, $response->status);
            $this->assertStringContainsString('sent=true', (string) $response->header('Location'));
        } finally {
            // Everything setUp() changed goes back, so that no test setting is stored.
            foreach ($this->savedSettings as $key => $value) {
                if ($value === null) {
                    unset($config->config[$key]);
                } else {
                    $config->config[$key] = $value;
                }
            }
            $config->save();
        }

        $mails = $this->site()->request('GET', '_test/mail/log')->json();
        $this->assertCount(1, $mails);
        $this->assertSame([['address' => $user->email, 'name' => '']], $mails[0]['to']);
        $this->assertSame([['address' => 'site@example.com', 'name' => 'Pinned Site']], $mails[0]['from']);
        $this->assertStringContainsString('Pinned Site', $mails[0]['subject']);
        $this->assertStringContainsString('account/password/reset/?email=' . urlencode($user->email) . '&amp;code=', $mails[0]['html']);
        $this->assertSame([], $this->site()->request('GET', '_test/mail/log')->json(), 'The log is emptied when it is read.');
    }
}
