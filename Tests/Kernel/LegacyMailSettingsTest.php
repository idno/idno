<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the email settings page and the test mail ask the site (`Idno\Legacy\LegacyMailSettings`), on a site of the test's own, each method against the
 * legacy expression it wraps. The adapter holds facts and writes what it is given: when the stored password is kept or removed, and what is acceptable, are
 * `MailSettingsController`'s (a unit test).
 */
final class LegacyMailSettingsTest extends PrivateSiteTestCase
{
    /**
     * One site for the class: each test sets the mail settings in memory in a process of its own and writes nothing (the one test that saves puts the
     * stored settings back exactly).
     */
    protected const SHARED_SITE = true;

    /** The member a test is signed in as. */
    protected function seedSharedSite(): void
    {
        $this->addUser('ada', 'correct-horse-battery-9', 'ada@example.com', true);
    }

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

    /**
     * Catches: the page saying a password is saved when none is, the sender line naming an address or a name that can start a header of its own (a line
     * break in either), and the member the test mail is offered to being anybody but the one who is signed in.
     */
    public function testWhetherThereIsAPasswordWhoMailIsSentAsAndWhoIsSignedIn(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $none = [$mail->hasPassword(), $mail->isConfigured(), $mail->currentMemberEmail()];
        $config->config['smtp_password'] = 'fake-password';
        $config->config['smtp_host'] = 'smtp.example.org';
        $config->config['from_email'] = "site@example.org\r\nBcc: spy@example.org";
        $config->config['from_name'] = "The\nSite";
        $site->session()->logUserOn(\Idno\Entities\User::getByHandle('ada'));

        return [$none, $mail->hasPassword(), $mail->isConfigured(), $mail->sender(), $mail->currentMemberEmail()];
        PHP);

        $this->assertSame([false, false, ''], $out[0], 'nobody is signed in');
        $this->assertTrue($out[1]);
        $this->assertFalse($out[2], 'a From address that is no address is no mail setup');
        $this->assertSame('The Site <site@example.org Bcc: spy@example.org>', $out[3], 'a line break starts nothing');
        $this->assertSame('ada@example.com', $out[4]);
    }

    /**
     * Catches: a save that loses the stored password when none is given, keeps it when it is to be removed, or stores the port as text.
     */
    public function testASaveWritesTheValuesAndOnlyTheAskedForPasswordChange(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $values = ['from_email' => 'a@example.org', 'from_name' => '', 'reply_to_email' => '', 'smtp_host' => 'smtp.example.org', 'smtp_port' => '587', 'smtp_secure' => 'tls', 'smtp_username' => 'u'];
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $stored = static fn () => $store->findLatest('config');
        $original = $stored();
        $config->config['smtp_password'] = 'first-fake';

        $mail->save($values, '', false);
        $kept = $stored()['smtp_password'];
        $mail->save($values, 'second-fake', false);
        $replaced = $stored()['smtp_password'];
        $mail->save($values, '', true);
        $removed = $stored()['smtp_password'];

        $result = [$kept, $replaced, $removed, $stored()['smtp_port'], $stored()['smtp_host']];
        $store->save('config', $original);

        return $result;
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

    /**
     * Catches: the administrator being shown a mail template's technical error (a path of the server) outside debug mode, which would leak how the site is
     * built to whoever reads the page (a member of staff, or a screenshot); a message written for the visitor is shown.
     */
    public function testATestMailThatCannotBeDrawnShowsOnlyWhatAVisitorMayRead(): void
    {
        $out = $this->runInSite(self::SEED . <<<'PHP'
        $directory = sys_get_temp_dir() . '/idno-mail-template-' . bin2hex(random_bytes(4));
        mkdir($directory . '/templates/email/admin', 0777, true);
        file_put_contents($directory . '/templates/email/admin/emailtest.tpl.php', '<?php throw $GLOBALS["mail_test_exception"];');
        \Idno\Core\Idno::container()->get(\Idno\Templating\TemplateCascade::class)->addBase($directory);
        $config->config['smtp_host'] = 'smtp.example.org';
        $config->config['from_email'] = 'site@example.org';
        $r = [];
        foreach ([['technical', new \Idno\Exceptions\TechnicalException('failed at /srv/secret/path.php')], ['friendly', new \RuntimeException('Written for the visitor')]] as [$name, $e]) {
            $GLOBALS['mail_test_exception'] = $e;
            $config->debug = false;
            $quiet = $mail->sendTest('admin@example.net');
            $config->debug = true;
            $loud = $mail->sendTest('admin@example.net');
            $r[$name] = [$quiet->sent, $quiet->threw, $quiet->explanation, $loud->explanation];
        }
        // (the directory made for the draw is removed, whatever the draws did)
        unlink($directory . '/templates/email/admin/emailtest.tpl.php');
        rmdir($directory . '/templates/email/admin');
        rmdir($directory . '/templates/email');
        rmdir($directory . '/templates');
        rmdir($directory);

        return $r;
        PHP);

        $this->assertSame([false, true], array_slice($out['technical'], 0, 2));
        $this->assertStringNotContainsString('secret', $out['technical'][2], 'outside debug mode the technical message is not shown');
        $this->assertNotSame('', $out['technical'][2]);
        $this->assertStringContainsString('/srv/secret/path.php', $out['technical'][3], 'in debug mode it is');
        $this->assertSame('Written for the visitor', $out['friendly'][2]);
    }
}
