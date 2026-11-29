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
 * What the email settings page and the test mail ask the site, over the legacy application: the stored settings, the mail class and the member who is
 * signed in. Facts, and the writing of the stored settings; the rules (what is acceptable, when the password is kept) are the service's.
 */
final class LegacyMailSettings implements MailSettings
{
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

    public function fixedSettings(): array
    {
        $fixed = array_keys((array) Idno::site()->config()->ini_config);

        return array_values(array_intersect(array_merge(MailSettingsInput::FIELDS, ['smtp_password']), $fixed));
    }

    public function hasPassword(): bool
    {
        return (string) Idno::site()->config()->smtp_password !== '';
    }

    public function isConfigured(): bool
    {
        return Email::isConfigured();
    }

    public function sender(): string
    {
        return Email::fromName() . ' <' . Email::headerText(Idno::site()->config()->from_email) . '>';
    }

    public function currentMemberEmail(): string
    {
        $user = Idno::site()->session()->currentUser();

        return $user ? (string) $user->email : '';
    }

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
