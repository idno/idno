<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Config\BootConfig;
use Idno\Core\Config;
use Tests\IdnoTestCase;

/**
 * A setting that comes from config.ini or the environment (the storage service's secret above all) must not be copied into the stored settings by
 * the next save of an unrelated setting: a secret in the database ends up in backups and in exports.
 */
final class BootSettingsNotStoredTest extends IdnoTestCase
{
    private array|false $originalRecord = false;

    /** Remembers the stored settings record so tearDown can put it back. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->originalRecord = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
    }

    /** Restores the stored settings record the test found. */
    protected function tearDown(): void
    {
        if ($this->originalRecord) {
            \Idno\Core\Idno::site()->db()->saveRecord('config', $this->originalRecord);
        }
        parent::tearDown();
    }

    public function testSavingNeverStoresWhatTheBootConfigurationGave(): void
    {
        $this->assertNotFalse($this->originalRecord, 'the test site needs a stored config record');
        $stored = $this->originalRecord;
        unset($stored['aws_s3_secret_access_key'], $stored['target_aws_secret'], $stored['cloudcube_access_key'], $stored['some_boot_default']);
        \Idno\Core\Idno::site()->db()->saveRecord('config', $stored);

        $boot = new BootConfig([
            'aws_s3_access_key_id' => 'AKIAEXAMPLEEXAMPLE',
            'aws_s3_secret_access_key' => 'boot-only-secret-value',
            'target_aws_key' => 'AKIATARGETEXAMPLE',
            'target_aws_secret' => 'boot-only-target-secret',
            'cloudcube_access_key' => 'cloud-cube-secret',
            'some_boot_default' => 'from the environment',
        ], false);
        $config = new Config($boot);
        $config->load();
        $config->title = 'A title saved by an ordinary settings save';
        $this->assertTrue($config->save());

        $record = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
        foreach (['aws_s3_access_key_id', 'aws_s3_secret_access_key', 'target_aws_key', 'target_aws_secret', 'cloudcube_access_key', 'some_boot_default'] as $name) {
            $this->assertArrayNotHasKey($name, $record, $name . ' came from the boot configuration and must not be stored');
        }
        $this->assertSame('A title saved by an ordinary settings save', $record['title']);
    }

    public function testASettingStoredBeforeKeepsItsOwnValueWhileBootOverridesIt(): void
    {
        $this->assertNotFalse($this->originalRecord, 'the test site needs a stored config record');
        $stored = $this->originalRecord;
        $stored['open_registration'] = true;
        \Idno\Core\Idno::site()->db()->saveRecord('config', $stored);

        $config = new Config(new BootConfig(['open_registration' => false], false));
        $config->load();
        $this->assertFalse($config->open_registration);
        $config->save();

        $this->assertTrue(\Idno\Core\Idno::site()->db()->getAnyRecord('config')['open_registration'], 'the administrator\'s own value stays in the stored settings');
        $this->assertFalse($config->open_registration, 'the boot value still wins when the site runs');
    }

    // Catches: a language set in config.ini or the environment copied into the stored settings by a save that is not the Site Settings form (a plugin switched on, mail settings), so it outlives the line being removed
    public function testALanguageFromTheBootConfigurationIsNotStoredByAnotherSave(): void
    {
        $this->assertNotFalse($this->originalRecord, 'the test site needs a stored config record');
        $stored = $this->originalRecord;
        unset($stored['language']);
        \Idno\Core\Idno::site()->db()->saveRecord('config', $stored);

        $config = new Config(new BootConfig(['language' => 'sw_KE'], false));
        $config->load();
        $this->assertSame('sw_KE', $config->language);
        $config->title = 'A title saved by an ordinary settings save';
        $this->assertTrue($config->save());

        $record = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
        $this->assertArrayNotHasKey('language', $record);
        $this->assertSame('A title saved by an ordinary settings save', $record['title']);
    }

    // Catches: a setting that an administrator changed away from its boot value silently not being kept
    public function testASettingChangedAwayFromItsBootValueIsStored(): void
    {
        $this->assertNotFalse($this->originalRecord, 'the test site needs a stored config record');
        $stored = $this->originalRecord;
        unset($stored['language']);
        \Idno\Core\Idno::site()->db()->saveRecord('config', $stored);

        $config = new Config(new BootConfig(['language' => 'sw_KE'], false));
        $config->load();
        $config->language = 'fr_FR';
        $this->assertTrue($config->save());

        $this->assertSame('fr_FR', \Idno\Core\Idno::site()->db()->getAnyRecord('config')['language']);
    }

    // Catches: storage credentials stored by an older version (target_aws_*, cloudcube_*) being read back into the running site's configuration
    public function testLoadingIgnoresStoredStorageSettingsOfEveryName(): void
    {
        $this->assertNotFalse($this->originalRecord, 'the test site needs a stored config record');
        $stored = $this->originalRecord;
        $stored['target_aws_secret'] = 'stored-target-secret';
        $stored['cloudcube_access_key'] = 'stored-cloudcube-secret';
        $stored['aws_session_token'] = 'stored-session-token';
        $stored['title'] = 'A stored title';
        \Idno\Core\Idno::site()->db()->saveRecord('config', $stored);

        $config = new Config(new BootConfig([], false));
        $config->load();

        $this->assertSame('A stored title', $config->title);
        foreach (['target_aws_secret', 'cloudcube_access_key', 'aws_session_token'] as $name) {
            $this->assertNull($config->$name, $name . ' is read from the boot configuration only');
        }
    }
}
