<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the email settings page and the test mail ask the site (`Idno\Legacy\LegacyMailSettings`), on a site of the test's own, each method against the
 * legacy expression it wraps. The adapter holds facts and writes what it is given: when the stored password is kept or removed, and what is acceptable, are
 * `MailSettingsPages`' (a unit test).
 */
final class LegacyMailSettingsTest extends PrivateSiteTestCase
{
    private const SEED = <<<'PHP'
    $site = \Idno\Core\Idno::site();
    $config = $site->config();
    $mail = new \Idno\Legacy\LegacyMailSettings();
    PHP;

    /** Catches: the form showing a port or security the mail class does not use, or none of the suggested STARTTLS before a mail server is set up. */
    public function testTheStoredValuesAreWhatTheFormShows(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $empty = $mail->storedValues();
        $config->config['smtp_host'] = 'smtp.example.org';
        $config->config['smtp_port'] = 465;
        $config->config['smtp_secure'] = 'ssl';
        $config->config['smtp_username'] = 'fake-user';
        $config->config['from_email'] = 'site@example.org';
        $config->config['from_name'] = 'A Name';
        $config->config['reply_to_email'] = 'reply@example.org';

        return ['empty' => $empty, 'set' => $mail->storedValues()];
        PHP);

        $this->assertSame('tls', $out['empty']['smtp_secure'], 'before a mail server is set up the usual security is suggested');
        $this->assertSame('', $out['empty']['smtp_port']);
        $this->assertSame(
            ['from_email' => 'site@example.org', 'from_name' => 'A Name', 'reply_to_email' => 'reply@example.org', 'smtp_host' => 'smtp.example.org', 'smtp_port' => '465', 'smtp_secure' => 'ssl', 'smtp_username' => 'fake-user'],
            $out['set']
        );
    }

    /** Catches: the page telling the administrator a stored setting is in effect when the configuration file overrides it. */
    public function testTheSettingsTheConfigurationFileFixesAreListed(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $before = $mail->fixedSettings();
        $config->ini_config['smtp_host'] = 'fixed.example.org';
        $config->ini_config['smtp_password'] = 'fake';
        $config->ini_config['title'] = 'Not a mail setting';

        return [$before, $mail->fixedSettings()];
        PHP);

        $this->assertSame([], $out[0]);
        $this->assertSame(['smtp_host', 'smtp_password'], $out[1], 'only mail settings, in the form\'s order');
    }

    /** Catches: the page saying a password is saved when none is, or the sender line naming another address than mail is sent from. */
    public function testWhetherThereIsAPasswordAndWhoMailIsSentAs(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $none = [$mail->hasPassword(), $mail->isConfigured()];
        $config->config['smtp_password'] = 'fake-password';
        $config->config['smtp_host'] = 'smtp.example.org';
        $config->config['from_email'] = "site@example.org";
        $config->config['from_name'] = 'The Site';

        return [$none, $mail->hasPassword(), $mail->isConfigured(), $mail->sender(), $mail->currentMemberEmail(), \Idno\Core\Email::fromName() . ' <site@example.org>'];
        PHP);

        $this->assertSame([false, false], $out[0]);
        $this->assertTrue($out[1]);
        $this->assertTrue($out[2]);
        $this->assertSame($out[5], $out[3]);
        $this->assertSame('', $out[4], 'nobody is signed in');
    }

    /**
     * Catches: a save that loses the stored password when none is given, keeps it when it is to be removed, or stores the port as text.
     */
    public function testASaveWritesTheValuesAndOnlyTheAskedForPasswordChange(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $values = ['from_email' => 'a@example.org', 'from_name' => '', 'reply_to_email' => '', 'smtp_host' => 'smtp.example.org', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'smtp_username' => 'u'];
        $stored = static fn () => \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest('config');
        $config->config['smtp_password'] = 'first-fake';

        $mail->save($values, '', false);
        $kept = $stored()['smtp_password'];
        $mail->save($values, 'second-fake', false);
        $replaced = $stored()['smtp_password'];
        $mail->save($values, '', true);
        $removed = $stored()['smtp_password'];

        return [$kept, $replaced, $removed, $stored()['smtp_port'], $stored()['smtp_host']];
        PHP);

        $this->assertSame(['first-fake', 'second-fake', '', 587, 'smtp.example.org'], $out);
    }

    /**
     * Catches: a test mail that reports success for a mail setting that cannot be used, or puts the password in what the administrator is told.
     */
    public function testTheTestMailIsSentOrSaysWhyItWasNot(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $config->config['smtp_host'] = 'smtp.example.org';
        $config->config['from_email'] = 'site@example.org';
        $config->config['smtp_password'] = 'secret-fake-password';
        $sent = $mail->sendTest('admin@example.net');
        $config->config['smtp_host'] = 'ftp://smtp.example.org';
        $refused = $mail->sendTest('admin@example.net');

        return [[$sent->sent, $sent->threw], [$refused->sent, $refused->threw, $refused->explanation]];
        PHP);

        $this->assertSame([true, false], $out[0]);
        $this->assertFalse($out[1][0]);
        $this->assertNotSame('', $out[1][2], 'a refusal says why');
        $this->assertStringNotContainsString('secret-fake-password', $out[1][2]);
    }
}
