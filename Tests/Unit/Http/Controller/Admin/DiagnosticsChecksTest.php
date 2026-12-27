<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\Admin\DiagnosticsChecks;
use Idno\Http\Controller\Admin\SiteAdministration;
use Idno\Install\ServerChecks;
use Idno\Storage\Files\FilesCheck;
use Tests\Unit\Storage\Files\FakeS3;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;

/**
 * The rules of the diagnostics page's quick checks, each on a site that has exactly one thing wrong. Each test names what an administrator would be
 * told wrongly (or not told) if the rule broke.
 */
final class DiagnosticsChecksTest extends TestCase
{
    /**
     * Makes a site with nothing wrong with it.
     */
    private function site(): ChecksSite
    {
        return new ChecksSite();
    }

    /**
     * Runs the diagnostics page's quick checks on the site.
     *
     * @return array<string, mixed> The overall status and the report of each check
     */
    private static function basics(ChecksSite $site): array
    {
        return (new DiagnosticsChecks($site, self::translation()))->basics();
    }

    /** The English sentence with its values put in. */
    private static function translation(): TemplateTranslation
    {
        return new class implements TemplateTranslation {
            /**
             * Gives the sentence back, with its values put in when there are any.
             */
            public function translate(string $text, array $subs = []): string
            {
                return $subs === [] ? $text : vsprintf($text, $subs);
            }

            /**
             * Gives the singular for a count of one and the plural otherwise, with the values or the count put in.
             */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /**
             * Says the language is American English.
             */
            public function locale(): string
            {
                return 'en_US';
            }
        };
    }

    // A healthy site must be told it is healthy: a false alarm on every page load teaches an administrator to ignore the page
    public function testASiteWithNothingWrongHasNoProblem(): void
    {
        $basics = self::basics($this->site());

        $this->assertSame('Ok', $basics['status']);
        foreach ($basics['report'] as $name => $check) {
            $this->assertSame('Ok', $check['status'], $name);
        }
    }

    // An upload folder the web server cannot write to must be reported: uploads would fail for members with no explanation
    public function testAnUnwritableUploadFolderIsReportedWithItsPath(): void
    {
        $site = $this->site();
        $site->folder = ['configured' => true, 'resolved' => '/srv/uploads/', 'directory' => true, 'readable' => true, 'writable' => false];

        $basics = self::basics($site);

        $this->assertSame('Failure', $basics['status']);
        $this->assertSame('Failure', $basics['report']['upload-path']['status']);
        $this->assertStringContainsString('write data to /srv/uploads/', $basics['report']['upload-path']['message']);
        $this->assertStringNotContainsString('read data', $basics['report']['upload-path']['message']);
    }

    // An unreadable upload folder is reported as unreadable (and a folder that is neither is told both)
    public function testAnUnreadableUploadFolderIsReported(): void
    {
        $site = $this->site();
        $site->folder = ['configured' => true, 'resolved' => '/srv/uploads/', 'directory' => true, 'readable' => false, 'writable' => false];

        $message = self::basics($site)['report']['upload-path']['message'];

        $this->assertStringContainsString('read data from /srv/uploads/', $message);
        $this->assertStringContainsString('write data to /srv/uploads/', $message);
    }

    // A configured upload path that is missing, or is a file, must say so, escaped (the message is printed as markup)
    public function testAnUploadPathThatIsNotADirectoryIsReportedAndEscaped(): void
    {
        $site = $this->site();
        $site->folder = ['configured' => true, 'resolved' => '/srv/<b>up</b>/', 'directory' => false, 'readable' => false, 'writable' => false];

        $message = self::basics($site)['report']['upload-path']['message'];

        $this->assertStringContainsString('doesn\'t exist or isn\'t a directory', $message);
        $this->assertStringContainsString('&lt;b&gt;', $message);
        $this->assertStringNotContainsString('<b>', $message);
    }

    private const BUCKET_SETTINGS = ['uploadpath' => 's3://' . FakeS3::BUCKET . '/up/', 'aws_region' => 'us-east-1', 'aws_endpoint' => 'http://s3.test', 'aws_path_style' => '1', 'aws_key' => 'AKIAEXAMPLEKEY', 'aws_secret' => 'wJalrEXAMPLESECRET'];

    /** The site whose files are in a bucket: what the adapter says of an `s3://` upload path (no folder), and what the check of the bucket found. */
    private function bucketSite(?\Closure $failWith = null): ChecksSite
    {
        $fake = new FakeS3();
        $fake->failWith = $failWith;
        $site = $this->site();
        $site->folder = ['configured' => true, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false];
        $site->store = FilesCheck::of(self::BUCKET_SETTINGS, $fake->client());

        return $site;
    }

    // A site whose files are in a bucket that works was told "the upload path doesn't exist or isn't a directory" on every visit to the page
    public function testAnObjectStoreUploadPathIsReportedAsWorkingWhenItIs(): void
    {
        $basics = self::basics($this->bucketSite());

        $this->assertSame('Ok', $basics['status']);
        $this->assertSame('Ok', $basics['report']['upload-path']['status']);
        $this->assertSame('', $basics['report']['upload-path']['message']);
    }

    // A bucket that cannot be used must say why (a different thing to fix each time), and say nothing a person who is not the maintainer could use: no key, no secret, no address of the bucket
    public function testABucketThatCannotBeUsedIsReportedWithTheReasonAndNoSecret(): void
    {
        $failures = [
            'unreachable' => fn (): string => 'Connection refused',
            'credentials' => fn (): array => [403, 'InvalidAccessKeyId'],
            'bucket' => fn (): array => [404, 'NoSuchBucket'],
            'region' => fn (): array => [400, 'AuthorizationHeaderMalformed'],
            'write' => fn (string $method): ?int => $method === 'PUT' ? 403 : null,
            'delete' => fn (string $method): ?int => $method === 'DELETE' ? 403 : null,
        ];
        $messages = [];
        foreach ($failures as $reason => $failure) {
            $basics = self::basics($this->bucketSite($failure));

            $this->assertSame('Failure', $basics['status'], $reason);
            $this->assertSame('Failure', $basics['report']['upload-path']['status'], $reason);
            $message = $basics['report']['upload-path']['message'];
            $this->assertNotSame('', $message, $reason);
            foreach (['AKIAEXAMPLEKEY', 'wJalrEXAMPLESECRET', 's3://', 's3.test', '/up/'] as $private) {
                $this->assertStringNotContainsString($private, $message, $reason);
            }
            $messages[$reason] = $message;
        }
        $this->assertCount(count($failures), array_unique($messages), 'each reason is told apart: they are fixed in different places');
    }

    // A wrong setting (half a key pair, an endpoint the rule refuses) was only logged by the factory: the page must show it, by the setting's name
    public function testAWrongObjectStorageSettingIsShownOnThePage(): void
    {
        $site = $this->site();
        $site->folder = ['configured' => true, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false];
        $site->store = FilesCheck::of(['aws_secret' => '', 'aws_endpoint' => ''] + self::BUCKET_SETTINGS);

        $message = self::basics($site)['report']['upload-path']['message'];

        $this->assertStringContainsString('aws_secret', $message);
        $this->assertStringNotContainsString('AKIAEXAMPLEKEY', $message);
    }

    // A site that keeps its files locally with no upload path configured must be told to set one; one that does not keep them locally must not
    public function testNoUploadPathIsAProblemOnlyForALocalFileSystem(): void
    {
        $local = $this->site();
        $local->filesystem = 'local';
        $other = $this->site();
        $other->filesystem = 's3';

        $this->assertSame('Failure', self::basics($local)['report']['upload-path']['status']);
        $this->assertSame('Ok', self::basics($other)['report']['upload-path']['status']);
    }

    // A missing PHP extension reported as fine would send an administrator hunting for the cause of an error elsewhere
    public function testAMissingExtensionIsReportedByName(): void
    {
        $site = $this->site();
        $site->missing = [ServerChecks::EXTENSIONS[0]];

        $basics = self::basics($site);

        $this->assertSame('Failure', $basics['status']);
        $this->assertSame('Failure', $basics['report']['php-extensions']['status']);
        $this->assertStringContainsString(ServerChecks::EXTENSIONS[0], $basics['report']['php-extensions']['message']);
    }

    // The requirements list must say, for each extension Idno needs, whether this server has it: a missing one shown as present hides the cause of errors elsewhere
    public function testTheRequirementsSayWhichExtensionsAreMissingAndWhetherPhpIsNewEnough(): void
    {
        $site = $this->site();
        $site->missing = [ServerChecks::EXTENSIONS[1]];
        $site->php = '8.1.0';

        $requirements = (new DiagnosticsChecks($site, self::translation()))->requirements();

        $this->assertFalse($requirements['php']['met']);
        $this->assertSame('8.1.0', $requirements['php']['installed']);
        $this->assertSame(ServerChecks::PHP_VERSION, $requirements['php']['required']);
        $this->assertSame(array_map(static fn (string $name): array => ['name' => $name, 'loaded' => $name !== ServerChecks::EXTENSIONS[1]], ServerChecks::EXTENSIONS), $requirements['extensions']);
    }

    // A PHP too old for Idno is a failure that names the version it has
    public function testAPhpThatIsTooOldIsAFailureThatNamesTheVersion(): void
    {
        $site = $this->site();
        $site->php = '8.1.0';

        $check = self::basics($site)['report']['php-version'];

        $this->assertSame('Failure', $check['status']);
        $this->assertStringContainsString('8.1.0', $check['message']);
    }

    // A site run from a git checkout, or over plain HTTP, is told so (a warning, not a failure of the report's other checks)
    public function testAGitCheckoutAndPlainHttpAreWarnings(): void
    {
        $site = $this->site();
        $site->packaged = false;
        $site->secure = false;

        $basics = self::basics($site);

        $this->assertSame('Warning', $basics['report']['package']['status']);
        $this->assertSame('Warning', $basics['report']['security']['status']);
        $this->assertSame('Failure', $basics['status']);
    }

    // Two settings records are almost certainly nothing, but the administrator is told how many were found
    public function testMoreThanOneConfigRecordIsAWarningWithTheCount(): void
    {
        $site = $this->site();
        $site->configs = 3;

        $check = self::basics($site)['report']['configuration'];

        $this->assertSame('Warning', $check['status']);
        $this->assertStringStartsWith('3 Config entries', $check['message']);
    }

    // What a plugin's `diagnostics/basics` listener adds must reach the page
    public function testTheListenersOfTheChecksHaveTheLastWord(): void
    {
        $site = $this->site();
        $site->add = ['status' => 'Failure', 'report' => ['plugin' => ['status' => 'Failure', 'message' => 'a plugin\'s check']]];

        $basics = self::basics($site);

        $this->assertSame('Failure', $basics['status']);
        $this->assertArrayHasKey('plugin', $basics['report']);
    }
}

/**
 * A site for the diagnostics checks to ask: each answer is a public property a test sets, so a site has exactly the one thing wrong the
 * test gives it.
 */
final class ChecksSite implements SiteAdministration
{
    public string $hub = '';

    public string $sessionId = '';

    public bool $packaged = true;

    public bool $secure = true;

    public string $php = PHP_VERSION;

    /** @var list<string> */
    public array $missing = [];

    public int $configs = 1;

    public string $filesystem = '';

    /** @var array{configured: bool, resolved: ?string, directory: bool, readable: bool, writable: bool} */
    public array $folder = ['configured' => false, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false];

    /** @var array<string, mixed>|null what a listener makes of the checks */
    public ?array $add = null;

    /** What the check of object storage says (null: the files are in a folder) */
    public ?FilesCheck $store = null;

    /**
     * Gives the stored hub address.
     */
    public function storedHub(): string
    {
        return $this->hub;
    }

    /**
     * Gives the session id the report names.
     */
    public function sessionIdForDiagnosticsReport(): string
    {
        return $this->sessionId;
    }

    /**
     * Says the site can be made private.
     */
    public function canMakeSitePrivate(): bool
    {
        return true;
    }

    /**
     * Says the site is not private.
     */
    public function isSitePrivate(): bool
    {
        return false;
    }

    /**
     * Accepts the settings and says they were saved.
     */
    public function saveSiteSettings(array $settings): bool
    {
        return true;
    }

    /**
     * Gives no address for composing a first post.
     */
    public function firstComposeUrl(): string
    {
        return '';
    }

    /**
     * Says mail is not set up.
     */
    public function mailIsSetUp(): bool
    {
        return false;
    }

    /**
     * Says the queue is not asynchronous.
     */
    public function queueIsAsynchronous(): bool
    {
        return false;
    }

    /**
     * Gives no statistics.
     */
    public function statistics(string $report): array
    {
        return [];
    }

    /**
     * Releases no session: there is none.
     */
    public function releaseSession(): void
    {
    }

    /**
     * Gives the installed version.
     */
    public function installedVersion(): string
    {
        return '2.0.0';
    }

    /**
     * Gives the build number.
     */
    public function build(): string
    {
        return '2026010100';
    }

    /**
     * Says whether the site is a packaged install.
     */
    public function isPackaged(): bool
    {
        return $this->packaged;
    }

    /**
     * Says whether the request is secure.
     */
    public function isSecure(): bool
    {
        return $this->secure;
    }

    /**
     * Gives the PHP version.
     */
    public function phpVersion(): string
    {
        return $this->php;
    }

    /**
     * Says whether a PHP extension is loaded: it is, unless the test listed it as missing.
     */
    public function isExtensionLoaded(string $extension): bool
    {
        return !in_array($extension, $this->missing, true);
    }

    /**
     * Gives the number of stored configuration records.
     */
    public function configRecordCount(): int
    {
        return $this->configs;
    }

    /**
     * Gives the name of the file system the files are on.
     */
    public function filesystem(): string
    {
        return $this->filesystem;
    }

    /**
     * Gives the state of the upload folder.
     */
    public function uploadFolder(): array
    {
        return $this->folder;
    }

    /**
     * Gives the check of object storage; null means the files are in a folder.
     */
    public function objectStorageCheck(): ?FilesCheck
    {
        return $this->store;
    }

    /**
     * Gives the basics a listener made of the checks when the test set one, and the given basics otherwise.
     */
    public function filterBasics(array $basics): array
    {
        return $this->add ?? $basics;
    }

    /**
     * Gives an empty configuration for the report.
     */
    public function configurationForDiagnosticsReport(): array
    {
        return ['config' => [], 'ini_config' => []];
    }

    /**
     * Gives an empty session for the report.
     */
    public function sessionForDiagnosticsReport(): array
    {
        return [];
    }

    /**
     * Gives the report as it is.
     */
    public function filterDiagnosticsReport(string $report): string
    {
        return $report;
    }

    /**
     * Gives the version with its build.
     */
    public function version(): string
    {
        return '2.0.0+1';
    }
}
