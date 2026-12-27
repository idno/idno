<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Email;
use Idno\Core\ExceptionMessage;
use Idno\Core\Idno;
use Idno\Http\Controller\Admin\MailSettings;
use Idno\Http\Controller\Admin\MailTestResult;
use Idno\Mail\MailSettingsInput;

/**
 * Adapts the email settings page and its test mail to the legacy application: the stored settings, the `Email` class and the signed-in member. It
 * reads facts and writes the stored settings. The rules (what is acceptable, when the password is kept) are the service's.
 */
final class LegacyMailSettings implements MailSettings
{
    /**
     * The mail settings as the form shows them. The password is never included. A site with no SMTP host yet is offered `tls` as its connection security.
     */
    public function storedValues(): array
    {
        $config = Idno::site()->config();
        $port = (int) $config->smtp_port;

        return [
            'from_email' => (string) $config->from_email,
            'from_name' => (string) $config->from_name,
            'reply_to_email' => (string) $config->reply_to_email,
            'smtp_host' => (string) $config->smtp_host,
            'smtp_port' => $port > 0 ? (string) $port : '',
            // Nothing set up yet: suggest what mail services expect
            'smtp_secure' => (string) $config->smtp_host === '' ? 'tls' : Email::security(),
            'smtp_username' => (string) $config->smtp_username,
        ];
    }

    /**
     * The mail settings that the server's boot configuration sets, which a change on the page could not override.
     */
    public function fixedSettings(): array
    {
        $fixed = array_keys((array) Idno::site()->config()->ini_config);

        return array_values(array_intersect(array_merge(MailSettingsInput::FIELDS, ['smtp_password']), $fixed));
    }

    /**
     * Whether a mail password (`smtp_password`) is stored.
     */
    public function hasPassword(): bool
    {
        return (string) Idno::site()->config()->smtp_password !== '';
    }

    /**
     * Whether the site has what it needs to send mail.
     */
    public function isConfigured(): bool
    {
        return Email::isConfigured();
    }

    /**
     * The sender as it appears in a message's From line, `Name <address>`.
     */
    public function sender(): string
    {
        return Email::fromName() . ' <' . Email::headerText(Idno::site()->config()->from_email) . '>';
    }

    /**
     * The email address of the member signed in, or an empty string when nobody is.
     */
    public function currentMemberEmail(): string
    {
        $user = Idno::site()->session()->currentUser();

        return $user ? (string) $user->email : '';
    }

    /**
     * Writes the values into the site settings and saves them. A non-empty `$password` replaces the stored one, and `$removePassword` clears it when none is given. False when the save fails.
     */
    public function save(array $values, string $password, bool $removePassword): bool
    {
        $config = Idno::site()->config();
        foreach ($values as $field => $value) {
            $config->config[$field] = $field === 'smtp_port' ? (int) $value : $value;
        }
        if ($password !== '') {
            $config->config['smtp_password'] = $password;
        } elseif ($removePassword) {
            $config->config['smtp_password'] = '';
        }

        return (bool) $config->save();
    }

    /**
     * Sends the test message to the address. The result says whether it was sent and, when not, a plain explanation without the user name or password.
     */
    public function sendTest(string $to): MailTestResult
    {
        try {
            $message = new Email();
            $message->addTo($to);
            $message->setBodyFromTemplate('admin/emailtest');

            if ($message->send()) {
                return new MailTestResult(true, '');
            }

            // One fixed sentence for the kind of failure and what the mail server answered, with no user name and no password
            return new MailTestResult(false, $message->explanation());
        } catch (\Exception $e) {
            return new MailTestResult(false, ExceptionMessage::forVisitor($e), true);
        }
    }
}
