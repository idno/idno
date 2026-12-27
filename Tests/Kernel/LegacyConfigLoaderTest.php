<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Config\LegacyConfigLoader;
use PHPUnit\Framework\TestCase;

/**
 * Pins the precedence of the former Config::loadIniFiles().
 */
final class LegacyConfigLoaderTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    /**
     * Makes a temporary project directory with a `configuration` folder and the given files.
     *
     * @param array<string, string> $files The contents of each file to write, by path relative to the project directory.
     * @return string The path of the project directory.
     */
    private function project(array $files = []): string
    {
        $dir = sys_get_temp_dir() . '/idno-config-test-' . bin2hex(random_bytes(6));
        mkdir($dir . '/configuration', 0777, true);
        $this->dirs[] = $dir;
        foreach ($files as $relative => $contents) {
            file_put_contents($dir . '/' . $relative, $contents);
        }
        return $dir;
    }

    /** Removes the project directories the test made. */
    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach (glob($dir . '/{,configuration/}*', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            @rmdir($dir . '/configuration');
            @rmdir($dir);
        }
        $this->dirs = [];
    }

    /**
     * Loads the boot configuration from a project directory.
     *
     * @param string $dir The project directory.
     * @param array $server Stand-in for the server variables.
     * @param array $env Stand-in for the environment variables.
     */
    private function load(string $dir, array $server = [], array $env = []): \Idno\Config\BootConfig
    {
        return (new LegacyConfigLoader())->load($dir, $server, $env);
    }

    public function testNoFilesIsDefault(): void
    {
        $this->assertTrue($this->load($this->project())->isDefault());
    }

    public function testReadsConfigurationDirectory(): void
    {
        $dir = $this->project(['configuration/config.ini' => "dbname = 'a'\n"]);
        $config = $this->load($dir);
        $this->assertSame('a', $config->get('dbname'));
        $this->assertFalse($config->isDefault());
    }

    public function testRootIniWinsOverConfigurationDirectory(): void
    {
        $dir = $this->project([
            'config.ini'               => "dbname = 'root'\n",
            'configuration/config.ini' => "dbname = 'conf'\n",
        ]);
        $this->assertSame('root', $this->load($dir)->get('dbname'));
    }

    public function testJsonOverridesIni(): void
    {
        $dir = $this->project([
            'configuration/config.ini'  => "dbname = 'a'\n",
            'configuration/config.json' => '{"dbname":"json"}',
        ]);
        $this->assertSame('json', $this->load($dir)->get('dbname'));
    }

    public function testIdnoEnvOverridesFiles(): void
    {
        $dir = $this->project(['configuration/config.ini' => "dbname = 'a'\n"]);
        $this->assertSame('env', $this->load($dir, ['IDNO_DBNAME' => 'env'])->get('dbname'));
    }

    /** A site owner who sets IDNO_DEBUG=false (any spelling of off) must not have visitors shown stack traces. */
    public function testAnEnvironmentSettingSaidOffIsOff(): void
    {
        foreach (['false', 'FALSE', 'Off', 'no', 'NONE'] as $word) {
            $this->assertTrue(empty($this->load($this->project(), ['IDNO_DEBUG' => $word])->get('debug')), $word);
        }
        foreach (['true', 'On', 'YES'] as $word) {
            $this->assertFalse(empty($this->load($this->project(), ['IDNO_DEBUG' => $word])->get('debug')), $word);
        }
        $this->assertTrue(empty($this->load($this->project(), ['KNOWN_DEBUG' => 'off'])->get('debug')));
    }

    /** IDNO_WALLED_GARDEN=false must not leave a site private: the setting is tested with empty(). */
    public function testAPrivateSiteSettingSaidOffInTheEnvironmentIsNotPrivate(): void
    {
        $this->assertTrue(empty($this->load($this->project(), ['IDNO_WALLED_GARDEN' => 'false'])->get('walled_garden')));
        $this->assertFalse(empty($this->load($this->project(), ['IDNO_WALLED_GARDEN' => 'yes'])->get('walled_garden')));
    }

    /** A plugin list set in the environment is text, never a list: the site must still answer (it once failed to boot) and keep no such plugin on. */
    public function testAPluginListSetInTheEnvironmentIsAnEmptyList(): void
    {
        foreach (['alwaysplugins', 'antiplugins', 'prerequisiteplugins'] as $name) {
            $this->assertSame([], $this->load($this->project(), ['IDNO_' . strtoupper($name) => 'none'])->get($name), $name);
            $this->assertSame([], $this->load($this->project(), ['KNOWN_' . strtoupper($name) => 'Status'])->get($name), $name);
        }
    }

    /** The environment and config.ini agree: the same word is the same value, for each setting the code tests as a boolean. */
    public function testAnEnvironmentWordIsWhatTheFileMakesOfIt(): void
    {
        foreach (['true', 'on', 'yes', 'false', 'off', 'no', 'none', 'null', 'NULL'] as $word) {
            $dir = $this->project(['configuration/config.ini' => "debug = $word\n"]);
            $this->assertSame($this->load($dir)->get('debug'), $this->load($this->project(), ['IDNO_DEBUG' => $word])->get('debug'), $word);
        }
    }

    /** Text and list settings are never read as on or off: `none` reaches the validation of trusted_proxies as text, a title of "No" stays "No". */
    public function testAValueMeantAsTextIsNeverTurnedIntoABoolean(): void
    {
        $config = $this->load($this->project(), [
            'IDNO_TRUSTED_PROXIES' => 'none', 'IDNO_HTTP_ALLOW_PRIVATE' => 'no', 'IDNO_HUB' => 'off', 'IDNO_DBPASS' => 'off', 'IDNO_SITE_SECRET' => 'no',
            'IDNO_TITLE' => 'No', 'IDNO_DBNAME' => 'none', 'IDNO_SMTP_PASSWORD' => 'true',
        ]);
        $this->assertSame('none', $config->get('trusted_proxies'));
        $this->assertSame('no', $config->get('http_allow_private'));
        $this->assertSame('off', $config->get('hub'));
        $this->assertSame('off', $config->get('dbpass'));
        $this->assertSame('no', $config->get('site_secret'));
        $this->assertSame('No', $config->get('title'));
        $this->assertSame('none', $config->get('dbname'));
        $this->assertSame('true', $config->get('smtp_password'));
    }

    /** "0", "1" and other text keep what was written (they already mean off, on and a value to anything that tests the setting). */
    public function testOtherValuesOfABooleanSettingAreKept(): void
    {
        foreach (['0', '1', 'maybe'] as $value) {
            $this->assertSame($value, $this->load($this->project(), ['IDNO_DEBUG' => $value])->get('debug'));
        }
    }

    // A database address or upload folder set in the environment did nothing where PHP leaves $_ENV empty (its production settings, the Docker image)
    public function testADatabaseAddressAndUploadFolderAreReadFromTheServerEnvironmentToo(): void
    {
        $config = $this->load($this->project(), [
            'IDNO_DATABASE_URL' => 'mysql://idno:secret@db.example.com:3307/site',
            'IDNO_UPLOAD_PATH'  => '/srv/uploads/',
        ]);
        $this->assertSame('site', $config->get('dbname'));
        $this->assertSame('db.example.com', $config->get('dbhost'));
        $this->assertSame('/srv/uploads/', $config->get('uploadpath'));
        $this->assertFalse($config->isDefault(), 'a site whose database is named this way is configured');

        $bucket = $this->load($this->project(), ['IDNO_AWS_S3_BUCKET' => 'media', 'IDNO_AWS_S3_REGION' => 'eu-west-1']);
        $this->assertSame('s3://media/', $bucket->get('uploadpath'));

        $both = $this->load($this->project(), ['IDNO_UPLOAD_PATH' => '/from/server/'], ['IDNO_UPLOAD_PATH' => '/from/env/']);
        $this->assertSame('/from/env/', $both->get('uploadpath'), 'where both are filled, $_ENV is the one read, as before');
    }

    public function testKnownEnvDoesNotOverrideIdnoEnv(): void
    {
        $config = $this->load($this->project(), ['IDNO_DBNAME' => 'i', 'KNOWN_DBNAME' => 'k']);
        $this->assertSame('i', $config->get('dbname'));
    }

    public function testKnownEnvUsedWhenNothingElseSet(): void
    {
        $this->assertSame('k', $this->load($this->project(), ['KNOWN_DBNAME' => 'k'])->get('dbname'));
    }

    public function testDatabaseUrlIsParsed(): void
    {
        $config = $this->load($this->project(), [], ['IDNO_DATABASE_URL' => 'mysql://u:p@h:3307/db']);
        $this->assertSame('mysql', $config->get('database'));
        $this->assertSame('db', $config->get('dbname'));
        $this->assertSame('u', $config->get('dbuser'));
        $this->assertSame('p', $config->get('dbpass'));
        $this->assertSame('h', $config->get('dbhost'));
        $this->assertSame(3307, $config->get('dbport'));
    }

    public function testAMysqlUrlIsReadAsBefore(): void
    {
        $config = $this->load($this->project(), [], ['KNOWN_DATABASE_URL' => 'mysql://u:p@h:3307/some/db']);
        $this->assertSame('mysql', $config->get('database'));
        $this->assertSame('db', $config->get('dbname'));
        $this->assertSame('u', $config->get('dbuser'));
        $this->assertSame('p', $config->get('dbpass'));
        $this->assertSame('h', $config->get('dbhost'));
        $this->assertSame(3307, $config->get('dbport'));
    }

    public function testASqliteUrlWithThreeSlashesIsRelative(): void
    {
        $config = $this->load($this->project(), [], ['IDNO_DATABASE_URL' => 'sqlite:///data/idno.sqlite']);
        $this->assertSame('sqlite', $config->get('database'));
        $this->assertSame('data/idno.sqlite', $config->get('dbname'));
        $this->assertNull($config->get('dbhost'));
    }

    public function testASqliteUrlWithFourSlashesIsAbsolute(): void
    {
        $config = $this->load($this->project(), [], ['IDNO_DATABASE_URL' => 'sqlite:////var/lib/idno.sqlite']);
        $this->assertSame('sqlite', $config->get('database'));
        $this->assertSame('/var/lib/idno.sqlite', $config->get('dbname'));
    }

    public function testASqliteMemoryUrl(): void
    {
        $config = $this->load($this->project(), [], ['IDNO_DATABASE_URL' => 'sqlite:///:memory:']);
        $this->assertSame('sqlite', $config->get('database'));
        $this->assertSame(':memory:', $config->get('dbname'));
    }

    public function testS3EnvMapsToUploadPath(): void
    {
        $config = $this->load($this->project(), [], [
            'IDNO_AWS_S3_BUCKET'            => 'b',
            'IDNO_AWS_S3_PATH_PREFIX'       => 'up',
            'IDNO_AWS_S3_ACCESS_KEY_ID'     => 'key',
            'IDNO_AWS_S3_SECRET_ACCESS_KEY' => 'secret',
            'IDNO_AWS_S3_REGION'            => 'eu-west-1',
        ]);
        $this->assertSame('s3://b/up/', $config->get('uploadpath'));
        $this->assertSame('local', $config->get('filesystem'));
        $this->assertSame('b', $config->get('aws_bucket'));
        $this->assertSame('key', $config->get('aws_key'));
        $this->assertSame('secret', $config->get('aws_secret'));
        $this->assertSame('eu-west-1', $config->get('aws_region'));
    }

    public function testTheObjectStorageServiceSettingsComeFromTheEnvironment(): void
    {
        $config = $this->load($this->project(), [
            'IDNO_AWS_ENDPOINT' => 'https://objects.example.net', 'IDNO_AWS_PATH_STYLE' => 'true', 'IDNO_AWS_ACL' => 'none',
        ]);
        $this->assertSame('https://objects.example.net', $config->get('aws_endpoint'));
        $this->assertSame('1', $config->get('aws_path_style'));
        $this->assertSame('none', $config->get('aws_acl'));

        // "false" is text that is not empty: unless it is read as off, a site told not to address buckets by path would.
        $this->assertEmpty($this->load($this->project(), ['IDNO_AWS_PATH_STYLE' => 'false'])->get('aws_path_style'));

        $config = $this->load($this->project(), [], [
            'IDNO_AWS_S3_BUCKET' => 'b', 'IDNO_AWS_S3_ENDPOINT' => 'https://objects.example.net', 'IDNO_AWS_S3_PATH_STYLE' => 'yes', 'IDNO_AWS_S3_ACL' => 'private',
        ]);
        $this->assertSame('https://objects.example.net', $config->get('aws_endpoint'));
        $this->assertSame('1', $config->get('aws_path_style'));
        $this->assertSame('private', $config->get('aws_acl'));
    }

    public function testUploadPathEnvOverridesS3AndFiles(): void
    {
        $dir = $this->project(['configuration/config.ini' => "uploadpath = '/from/ini'\n"]);
        $config = $this->load($dir, [], ['IDNO_UPLOAD_PATH' => '/from/env']);
        $this->assertSame('/from/env/', $config->get('uploadpath'));
    }

    public function testEnvironmentSpecialsBeatJsonFromSameDirectory(): void
    {
        $dir = $this->project(['configuration/config.json' => '{"dbname":"json"}']);
        $config = $this->load($dir, [], ['IDNO_DATABASE_URL' => 'mysql://u:p@h/fromurl']);
        $this->assertSame('fromurl', $config->get('dbname'));
        $this->assertSame('json', $this->load($dir)->get('dbname'));
    }

    public function testADatabaseNamedByTheEnvironmentAloneIsAnInstalledSite(): void
    {
        // A container is configured by its environment, with no configuration file.
        $this->assertFalse($this->load($this->project(), [], ['IDNO_DATABASE_URL' => 'mysql://u:p@h/db'])->isDefault());
        $this->assertFalse($this->load($this->project(), ['IDNO_DATABASE' => 'sqlite', 'IDNO_DBNAME' => 'data/idno.sqlite'])->isDefault());
        $this->assertFalse($this->load($this->project(), ['KNOWN_DATABASE' => 'mysql'])->isDefault());
    }

    public function testAnEnvironmentThatNamesNoDatabaseIsNotAnInstalledSite(): void
    {
        $this->assertTrue($this->load($this->project())->isDefault());
        $this->assertTrue($this->load($this->project(), ['IDNO_DOMAIN' => 'example.com', 'IDNO_PORT' => '80', 'IDNO_DBNAME' => 'idno', 'IDNO_DATABASE' => ' '])->isDefault());
        $this->assertTrue($this->load($this->project(), ['IDNO_DATABASE' => ['x']])->isDefault());
    }

    public function testIniBeatsKnownEnv(): void
    {
        $dir = $this->project(['configuration/config.ini' => "dbname = 'a'\n"]);
        $this->assertSame('a', $this->load($dir, ['KNOWN_DBNAME' => 'k'])->get('dbname'));
    }

    public function testEnvironmentSpecialsBeatKnownEnv(): void
    {
        $config = $this->load($this->project(), ['KNOWN_DBNAME' => 'k'], ['IDNO_DATABASE_URL' => 'mysql://u:p@h/fromurl']);
        $this->assertSame('fromurl', $config->get('dbname'));
    }

    public function testIdnoEnvBeatsEnvironmentSpecials(): void
    {
        $config = $this->load($this->project(), ['IDNO_DBNAME' => 'fromidno'], ['IDNO_DATABASE_URL' => 'mysql://u:p@h/fromurl']);
        $this->assertSame('fromidno', $config->get('dbname'));
    }

    public function testIdnoDatabaseUrlBeatsKnownDatabaseUrl(): void
    {
        $config = $this->load($this->project(), [], [
            'IDNO_DATABASE_URL'  => 'mysql://u:p@h/idnodb',
            'KNOWN_DATABASE_URL' => 'mysql://u:p@h/knowndb',
        ]);
        $this->assertSame('idnodb', $config->get('dbname'));
    }

    public function testUploadPathEnvBeatsS3UploadPath(): void
    {
        $config = $this->load($this->project(), [], [
            'IDNO_AWS_S3_BUCKET' => 'b',
            'IDNO_UPLOAD_PATH'   => '/explicit',
        ]);
        $this->assertSame('/explicit/', $config->get('uploadpath'));
    }

    public function testConfigurationJsonBeatsRootJson(): void
    {
        $dir = $this->project([
            'config.json'               => '{"dbname":"rootjson"}',
            'configuration/config.json' => '{"dbname":"confjson"}',
        ]);
        $this->assertSame('confjson', $this->load($dir)->get('dbname'));
    }

    public function testRootJsonBeatsRootIni(): void
    {
        $dir = $this->project([
            'config.ini'  => "dbname = 'rootini'\n",
            'config.json' => '{"dbname":"rootjson"}',
        ]);
        $this->assertSame('rootjson', $this->load($dir)->get('dbname'));
    }

    public function testRootJsonBeatsConfigurationIni(): void
    {
        $dir = $this->project([
            'config.json'              => '{"dbname":"rootjson"}',
            'configuration/config.ini' => "dbname = 'confini'\n",
        ]);
        $this->assertSame('rootjson', $this->load($dir)->get('dbname'));
    }

    public function testNonStringUploadPathFromJsonIsCoerced(): void
    {
        $dir = $this->project(['configuration/config.json' => '{"uploadpath":5}']);
        $this->assertSame('5/', $this->load($dir)->get('uploadpath'));
    }

    public function testBooleanUploadPathFromJsonIsCoerced(): void
    {
        $dir = $this->project(['configuration/config.json' => '{"uploadpath":true}']);
        $this->assertSame('1/', $this->load($dir)->get('uploadpath'));
    }

    public function testUploadPathGetsTrailingSlash(): void
    {
        $dir = $this->project(['configuration/config.ini' => "uploadpath = '/data/up'\n"]);
        $this->assertSame('/data/up/', $this->load($dir)->get('uploadpath'));
    }

    public function testPathAndHostCannotBeSet(): void
    {
        $dir = $this->project(['configuration/config.ini' => "path = '/x'\nhost = 'h'\n"]);
        $config = $this->load($dir, ['IDNO_PATH' => '/y', 'IDNO_HOST' => 'z']);
        $this->assertFalse($config->has('path'));
        $this->assertFalse($config->has('host'));
    }

    public function testArraysMerge(): void
    {
        $dir = $this->project(['configuration/config.ini' => "alwaysplugins[] = 'A'\nantiplugins[] = 'B'\n"]);
        $config = $this->load($dir);
        $this->assertSame(['A'], $config->get('alwaysplugins'));
        $this->assertSame(['B'], $config->get('antiplugins'));
    }

    public function testDomainAndPortEnvBecomeConfigKeys(): void
    {
        $config = $this->load($this->project(), ['IDNO_DOMAIN' => 'example.com', 'IDNO_PORT' => '8089']);
        $this->assertSame('example.com', $config->get('domain'));
        $this->assertSame('8089', $config->get('port'));
    }

    public function testPerHostIniIsIgnored(): void
    {
        $dir = $this->project(['configuration/example.com.ini' => "perhostkey = 'yes'\n"]);
        $config = $this->load($dir, ['HTTP_HOST' => 'example.com', 'SERVER_NAME' => 'example.com']);
        $this->assertFalse($config->has('perhostkey'));
        $this->assertTrue($config->isDefault());
    }
}
