<?php

declare(strict_types=1);

namespace Tests\Mail;

use Idno\Core\Email;
use Idno\Core\Idno;
use Idno\Entities\Invitation;
use Tests\Fixtures\TestMailTransportFactory;
use Tests\IdnoTestCase;

/**
 * Mail delivered to a REAL mail server, Mailpit (https://mailpit.axllent.org), over its three kinds of
 * connection: plain, STARTTLS on 587 and implicit TLS on 465, each with a login, and read back through
 * Mailpit's API: subject, both bodies, From, To and Reply-To. The messages go through the production
 * mailer and transport; only the address is the test wiring's (the identity here: the settings name the
 * Mailpit server's own host and port).
 *
 * It runs only in `composer test:mail` (Tests/rig/mail.sh, in Docker, where the three Mailpit servers are
 * on a network of their own), and in the CI job `mail`. It skips without IDNO_TEST_MAILPIT_SMTP and
 * IDNO_TEST_MAILPIT_API, and the runner (Tests/rig/mail-check.php) fails a run in which it skipped.
 *
 * IDNO_TEST_MAILPIT_SMTP and IDNO_TEST_MAILPIT_API are `plain=<value>,starttls=<value>,tls=<value>`: the
 * SMTP host:port and the API's base URL of each server. IDNO_TEST_MAILPIT_CA is the PEM file of the
 * authority that signed the servers' certificates.
 */
final class MailpitDeliveryTest extends IdnoTestCase
{
    use MailTestSupport;

    /** @var array<string, string> */
    private array $smtpServers = [];

    /** @var array<string, string> */
    private array $apis = [];

    private string $ca = '';

    /**
     * Reads the Mailpit servers, their APIs and the certificate authority from the environment, and skips the test when they are not named.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $smtp = (string) getenv('IDNO_TEST_MAILPIT_SMTP');
        $api = (string) getenv('IDNO_TEST_MAILPIT_API');
        if ($smtp === '' || $api === '') {
            $this->markTestSkipped('IDNO_TEST_MAILPIT_SMTP and IDNO_TEST_MAILPIT_API name the Mailpit servers: composer test:mail runs this test.');
        }
        $this->smtpServers = self::map($smtp);
        $this->apis = self::map($api);
        $this->ca = (string) getenv('IDNO_TEST_MAILPIT_CA');
        $this->mailSetUp();
    }

    /**
     * Puts the mail settings and environment back, when the test ran.
     */
    protected function tearDown(): void
    {
        if ($this->smtpServers !== []) {
            $this->mailTearDown();
        }
        parent::tearDown();
    }

    /**
     * Reads a `name=value,name=value` list.
     *
     * @param string $value The list, as the environment variable holds it.
     * @return array<string, string> The value of each name.
     */
    private static function map(string $value): array
    {
        $map = [];
        foreach (explode(',', $value) as $pair) {
            [$name, $address] = explode('=', $pair, 2) + [1 => ''];
            $map[trim($name)] = trim($address);
        }

        return $map;
    }

    /**
     * The three kinds of connection to Mailpit.
     *
     * @return iterable<string, array{string, int, string}> Each case is the server's name in the environment lists, the port, and the site's secure setting (empty, tls or ssl).
     */
    public static function connections(): iterable
    {
        yield 'plain, with a login' => ['plain', 1025, ''];
        yield 'STARTTLS on 587, with a login' => ['starttls', 587, 'tls'];
        yield 'implicit TLS on 465, with a login' => ['tls', 465, 'ssl'];
    }

    /**
     * A password reset, an invitation and an error alert are delivered over the connection and read back from Mailpit with their subject, bodies and addresses.
     *
     * @dataProvider connections
     *
     * @param string $kind The server's name in the environment lists: plain, starttls or tls.
     * @param int $port The SMTP port the site's settings name.
     * @param string $secure The site's secure setting for the connection.
     */
    public function testTheFourMailsAreDeliveredAndReadBack(string $kind, int $port, string $secure): void
    {
        $address = $this->smtpServers[$kind];
        [$host] = explode(':', $address);
        // The settings name the server's own host and port: the test wiring's address is the same one.
        $this->mailEnvironment(TestMailTransportFactory::DELIVER, $address);
        if ($this->ca !== '') {
            $this->mailEnvironment(TestMailTransportFactory::CAFILE, $this->ca);
        }
        $this->mailSettings(['smtp_host' => $host, 'smtp_port' => $port, 'smtp_secure' => $secure, 'smtp_username' => 'mailer', 'smtp_password' => 'p@ss:w/rd%#? é', 'oops_notify' => 'ops@example.net', 'title' => 'Mailpit Site']);
        $this->deleteAll($kind);

        // The password reset, as LegacyPasswordResets::mailCode() builds it.
        $reset = new Email();
        $reset->addTo('someone@example.net');
        $reset->setBodyFromTemplate('account/password', ['email' => 'someone@example.net', 'code' => 'code-1']);
        $this->assertSame(1, $reset->send(), 'password reset ' . $this->mailErrorLogContents());

        // An invitation (with a Reply-To).
        $previous = $this->swapUser($this->admin());
        $invitation = new Invitation();
        try {
            $this->assertSame(1, $invitation->sendToEmail('invitee@example.org', 'inviter@example.com'), 'invitation');
        } finally {
            $this->swapUser($previous);
            $invitation->delete();
        }

        // The admin's test mail.
        $test = new Email();
        $test->addTo('admin@example.net');
        $test->setBodyFromTemplate('admin/emailtest');
        $this->assertSame(1, $test->send(), 'test mail');

        // The alert for a fatal error.
        \Idno\Core\Logging::oopsAlert('Something broke', 'Oh no');

        $this->assertSame($port, TestMailTransportFactory::built()[0]['port'], 'the port the settings mean');
        $this->assertSame($secure === 'ssl', TestMailTransportFactory::built()[0]['implicitTls']);
        $this->assertSame($secure === 'tls', TestMailTransportFactory::built()[0]['requireTls']);

        $messages = $this->messages($kind);
        $this->assertCount(4, $messages, 'four mails arrived');
        $bySubject = [];
        foreach ($messages as $message) {
            $bySubject[$message['Subject']] = $message;
        }
        $this->assertEqualsCanonicalizing([
            'Reset your password for Mailpit Site',
            "You've been invited to join Mailpit Site",
            'Test email from Mailpit Site',
            'Error on ' . parse_url(Idno::site()->config()->getDisplayURL(), PHP_URL_HOST) . ': Oh no',
        ], array_keys($bySubject));

        $reset = $bySubject['Reset your password for Mailpit Site'];
        $this->assertSame('site@example.com', $reset['From']['Address']);
        $this->assertSame('Mailpit Site', $reset['From']['Name']);
        $this->assertSame(['someone@example.net'], array_column($reset['To'], 'Address'));
        $this->assertStringContainsString('account/password/reset/?email=someone%40example.net&code=code-1', $reset['Text']);
        $this->assertStringContainsString('<html', $reset['HTML']);

        $invited = $bySubject["You've been invited to join Mailpit Site"];
        $this->assertSame(['invitee@example.org'], array_column($invited['To'], 'Address'));
        $this->assertSame(['inviter@example.com'], array_column($invited['ReplyTo'], 'Address'));
        $this->assertNotSame('', $invited['Text']);
        $this->assertNotSame('', $invited['HTML']);

        $test = $bySubject['Test email from Mailpit Site'];
        $this->assertSame(['admin@example.net'], array_column($test['To'], 'Address'));
        $this->assertNotSame('', $test['Text']);
        $this->assertNotSame('', $test['HTML']);

        $alert = $bySubject['Error on ' . parse_url(Idno::site()->config()->getDisplayURL(), PHP_URL_HOST) . ': Oh no'];
        $this->assertSame(['ops@example.net'], array_column($alert['To'], 'Address'));
        $this->assertStringContainsString('Something broke', $alert['Text']);
        $this->assertStringContainsString('Something broke', $alert['HTML']);
    }

    /**
     * Empties the mailbox of a Mailpit server.
     *
     * @param string $kind The server's name in the environment lists.
     */
    private function deleteAll(string $kind): void
    {
        $this->api($kind, 'DELETE', '/api/v1/messages');
    }

    /**
     * Every message in a Mailpit server's mailbox.
     *
     * @param string $kind The server's name in the environment lists.
     * @return list<array<string, mixed>> The messages, each in full.
     */
    private function messages(string $kind): array
    {
        $summaries = $this->api($kind, 'GET', '/api/v1/messages?limit=50');
        $messages = [];
        foreach ($summaries['messages'] ?? [] as $summary) {
            $messages[] = $this->api($kind, 'GET', '/api/v1/message/' . $summary['ID']);
        }

        return $messages;
    }

    /**
     * Calls a Mailpit server's API and decodes the answer.
     *
     * @param string $kind The server's name in the environment lists.
     * @param string $method The HTTP method.
     * @param string $path The API path, with any query.
     * @return array<string, mixed> The decoded answer; empty when the answer is empty or just ok.
     */
    private function api(string $kind, string $method, string $path): array
    {
        $context = stream_context_create(['http' => ['method' => $method, 'timeout' => 20, 'ignore_errors' => true]]);
        $body = @file_get_contents(rtrim($this->apis[$kind], '/') . $path, false, $context);
        $this->assertNotFalse($body, 'Mailpit\'s API answered ' . $path);

        return $body === '' || $body === 'ok' ? [] : (array) json_decode($body, true);
    }
}
