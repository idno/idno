<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesFolderChoice;
use Idno\Storage\Files\FilesFolderSettler;
use Idno\Storage\Files\FileStore;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * How the file store settles on the folder of the site's files when several unknown folders exist: one warning that names the setting to add, with a bounded, printable folder name.
 */
final class FilesFolderSettlerTest extends TestCase
{
    private const ID = '0123456789abcdef0123456789abcdef';

    /** A logger that keeps the messages it is given. */
    private static function log(): object
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            /**
             * Keeps the message.
             *
             * @param mixed $level the log level
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
    }

    /** Catches: a site with several unknown folders logging the same warning on every lookup (or none, so its owner never learns which setting to add), or a folder name that is not printable or is very long going into the log as it is. */
    public function testSeveralFoldersAreWarnedOfOnceNamingTheSettingAndNoControlCharacters(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write((string) FileStore::pathIn("a.ex\u{e4}mple" . str_repeat('x', 200), self::ID), 'x');
        $filesystem->write((string) FileStore::pathIn('b.example', self::ID), 'x');
        $log = self::log();
        $settler = new FilesFolderSettler(new FilesFolderChoice($filesystem), $log);
        $ids = static fn (): array => [self::ID];

        $this->assertSame(FilesFolderChoice::AMBIGUOUS, $settler->settle(['example.com'], false, $ids)->kind);
        $settler->settle(['example.com'], false, $ids);

        $this->assertCount(1, $log->lines);
        $this->assertStringContainsString('file_path_host', $log->lines[0]);
        $this->assertSame(0, preg_match('/[^\x20-\x7e]/', $log->lines[0]), 'only printable characters');
        $this->assertLessThan(500, strlen($log->lines[0]), 'a long name is cut');
    }

    /** Catches: a split site that is silently served from one of its folders, with nothing to say which. */
    public function testASplitSiteIsWarnedOfOnceNamingTheFolderInUse(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write((string) FileStore::pathIn('new.example', self::ID), 'x');
        $filesystem->write((string) FileStore::pathIn('old.example', 'fedcba9876543210fedcba9876543210'), 'x');
        $log = self::log();
        $settler = new FilesFolderSettler(new FilesFolderChoice($filesystem), $log);

        $settler->settle(['new.example', 'old.example'], true, static fn (): array => []);
        $settler->settle(['new.example', 'old.example'], true, static fn (): array => []);

        $this->assertCount(1, $log->lines);
        $this->assertStringContainsString('new.example', $log->lines[0]);
        $this->assertStringContainsString('file_path_host', $log->lines[0]);
    }

    /** Catches: a lookup that fails being answered as a folder (the caller would keep it, or write to it). */
    public function testAFailedLookupIsLoggedOnceAndDecidesNothing(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(false);
        $filesystem->method('listContents')->willThrowException(UnableToListContents::atLocation('', false, new \RuntimeException('outage')));
        $log = self::log();
        $settler = new FilesFolderSettler(new FilesFolderChoice($filesystem), $log);

        $result = $settler->settle(['example.com'], false, static fn (): array => [self::ID]);
        $settler->settle(['example.com'], false, static fn (): array => [self::ID]);

        $this->assertSame(FilesFolderChoice::FAILED, $result->kind);
        $this->assertNull($result->folder);
        $this->assertCount(1, $log->lines);
    }

    /** Catches: records that could not be read being taken for "the site has no files", so that its first upload makes a folder of its own. */
    public function testRecordsThatCannotBeReadAreAFailedLookup(): void
    {
        $log = self::log();
        $settler = new FilesFolderSettler(new FilesFolderChoice(new Filesystem(new InMemoryFilesystemAdapter())), $log);

        $result = $settler->settle(['example.com'], false, static fn (): array => throw new \Idno\Storage\Files\FileStoreException('the records could not be read'));

        $this->assertSame(FilesFolderChoice::FAILED, $result->kind);
        $this->assertCount(1, $log->lines);
    }
}
