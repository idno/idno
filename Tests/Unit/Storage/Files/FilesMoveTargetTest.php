<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Exceptions\TechnicalException;
use Idno\Storage\Files\FilesMoveTarget;
use Idno\Storage\Files\FilesPlace;
use PHPUnit\Framework\TestCase;

/**
 * The target of a move of the site's files: whose settings it is reached with (the site's key must not go to another service), that no secret is
 * shown or kept in a message, and that a copy never reads what it writes.
 */
final class FilesMoveTargetTest extends TestCase
{
    private const BOOT = ['uploadpath' => '/srv/old/', 'aws_key' => 'SITEKEY', 'aws_secret' => 'SITESECRET', 'aws_region' => 'eu-west-1', 'aws_endpoint' => 'https://objects.site.example', 'aws_path_style' => 'true'];

    /** @var list<string> */
    private array $directories = [];

    /**
     * Removes the temporary directories and links the tests made.
     */
    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            @unlink($directory . '/link');
            @rmdir($directory . '/real/inner');
            @rmdir($directory . '/real');
            @rmdir($directory);
        }
    }

    public function testTheSitesOwnS3SettingsAreUsedWhenTheTargetNamesNone(): void
    {
        $target = FilesMoveTarget::resolve('s3://new-bucket/files', self::BOOT, []);

        $this->assertSame('s3://new-bucket/files/', $target->config['uploadpath']);
        $this->assertSame('SITEKEY', $target->config['aws_key']);
        $this->assertSame('https://objects.site.example', $target->config['aws_endpoint']);
        $this->assertFalse($target->ownService);
    }

    public function testAnotherRegionReplacesTheSitesAndNothingElseDoes(): void
    {
        $target = FilesMoveTarget::resolve('s3://new-bucket/', self::BOOT, ['IDNO_TARGET_AWS_REGION' => 'us-east-2']);

        $this->assertSame('us-east-2', $target->config['aws_region']);
        $this->assertSame('SITEKEY', $target->config['aws_key']);
        $this->assertSame('https://objects.site.example', $target->config['aws_endpoint']);
    }

    public function testATargetWithItsOwnKeyTakesNoSettingOfTheSiteSoTheSitesKeyIsNeverSentToAnotherService(): void
    {
        $target = FilesMoveTarget::resolve('s3://new-bucket/', self::BOOT, ['IDNO_TARGET_AWS_KEY' => 'NEWKEY', 'IDNO_TARGET_AWS_SECRET' => 'NEWSECRET']);

        $this->assertTrue($target->ownService);
        $this->assertSame('NEWKEY', $target->config['aws_key']);
        $this->assertArrayNotHasKey('aws_endpoint', $target->config, 'the site\'s endpoint is not the new target\'s');
        $this->assertArrayNotHasKey('aws_region', $target->config);
        $this->assertArrayNotHasKey('aws_path_style', $target->config);
    }

    public function testAnotherServiceWithoutItsOwnKeyIsRefusedAndNoValueIsInTheMessage(): void
    {
        try {
            FilesMoveTarget::resolve('s3://new-bucket/', self::BOOT, ['IDNO_TARGET_AWS_ENDPOINT' => 'https://other.example']);
            $this->fail('refused');
        } catch (TechnicalException $e) {
            $this->assertStringContainsString('aws_key', $e->getMessage());
            foreach (['SITEKEY', 'SITESECRET', 'other.example'] as $value) {
                $this->assertStringNotContainsString($value, $e->getMessage());
            }
        }
    }

    public function testHalfAKeyPairIsRefusedByTheFactorysOwnRule(): void
    {
        $this->expectException(TechnicalException::class);
        FilesMoveTarget::resolve('s3://new-bucket/', [], ['IDNO_TARGET_AWS_KEY' => 'NEWKEY']);
    }

    public function testNoSecretIsInTheLinesOfConfigIni(): void
    {
        $target = FilesMoveTarget::resolve('s3://new-bucket/files/', self::BOOT, []);
        $own    = FilesMoveTarget::resolve('s3://new-bucket/files/', self::BOOT, ['IDNO_TARGET_AWS_KEY' => 'NEWKEY', 'IDNO_TARGET_AWS_SECRET' => 'NEWSECRET', 'IDNO_TARGET_AWS_ENDPOINT' => 'https://own.example']);

        $lines = implode("\n", [...$target->iniLines(), ...$own->iniLines()]);

        $this->assertStringContainsString("uploadpath = 's3://new-bucket/files/'", $lines);
        $this->assertStringContainsString("aws_endpoint = 'https://own.example'", $lines);
        foreach (['SITEKEY', 'SITESECRET', 'NEWKEY', 'NEWSECRET'] as $secret) {
            $this->assertStringNotContainsString($secret, $lines);
        }
    }

    public function testADirectoryTargetMustBeAbsoluteAndTakesNoS3Variables(): void
    {
        foreach ([['relative/dir', []], ['/srv/new', ['IDNO_TARGET_AWS_KEY' => 'NEWKEY']], ['', []], ['ftp://host/dir', []], ['s3://', []], ['/srv/"quoted"', []], ['/']] as $case) {
            try {
                FilesMoveTarget::resolve($case[0], self::BOOT, $case[1] ?? []);
                $this->fail('refused: ' . $case[0]);
            } catch (TechnicalException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('/srv/new/', FilesMoveTarget::resolve('/srv/new', self::BOOT, [])->config['uploadpath']);
    }

    public function testThePlaceThatIsTheSourceOrHoldsOrIsInsideItIsRecognisedThroughLinks(): void
    {
        $root = sys_get_temp_dir() . '/idno-place-' . bin2hex(random_bytes(5));
        mkdir($root . '/real/inner', 0777, true);
        symlink($root . '/real', $root . '/link');
        $this->directories[] = $root;
        $real = FilesPlace::fromConfig(['uploadpath' => $root . '/real/']);

        $this->assertTrue($real->sameAs(FilesPlace::fromConfig(['uploadpath' => $root . '/link'])), 'a link to the directory is the directory');
        $this->assertTrue($real->sameAs(FilesPlace::fromConfig(['uploadpath' => $root . '/real/../real'])));
        $this->assertTrue($real->overlaps(FilesPlace::fromConfig(['uploadpath' => $root . '/link/inner'])));
        $this->assertTrue($real->overlaps(FilesPlace::fromConfig(['uploadpath' => $root . '/link/not/made/yet'])), 'also a directory that does not exist yet');
        $this->assertTrue(FilesPlace::fromConfig(['uploadpath' => $root])->overlaps($real));
        $this->assertFalse($real->overlaps(FilesPlace::fromConfig(['uploadpath' => $root . '/real-not'])), 'a name that only begins the same is another directory');
    }

    public function testBucketsAndPrefixesOverlapOnlyOnTheSameServiceAndWhenOneHoldsTheOther(): void
    {
        $up = FilesPlace::fromConfig(['uploadpath' => 's3://bucket/up/']);

        $this->assertTrue($up->sameAs(FilesPlace::fromConfig(['uploadpath' => 's3://bucket/up'])));
        $this->assertTrue($up->overlaps(FilesPlace::fromConfig(['uploadpath' => 's3://bucket/up/new/'])));
        $this->assertTrue($up->overlaps(FilesPlace::fromConfig(['uploadpath' => 's3://bucket/'])), 'the whole bucket holds a prefix');
        $this->assertFalse($up->overlaps(FilesPlace::fromConfig(['uploadpath' => 's3://bucket/upload/'])));
        $this->assertFalse($up->overlaps(FilesPlace::fromConfig(['uploadpath' => 's3://other/up/'])));
        $this->assertFalse($up->overlaps(FilesPlace::fromConfig(['uploadpath' => 's3://bucket/up/', 'aws_endpoint' => 'https://elsewhere.example'])), 'the same names on another service are another place');
        $this->assertFalse($up->overlaps(FilesPlace::fromConfig(['uploadpath' => '/srv/up/'])));
    }
}
