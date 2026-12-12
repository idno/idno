<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesFolderChoice;
use Idno\Storage\Files\FilesFolderSettler;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class FilesFolderSettlerTest extends TestCase
{
    /** Catches: a site with several unknown folders logging the same warning on every lookup (or none, so its owner never learns which setting to add). */
    public function testSeveralUnknownFoldersAreWarnedOfOnceNamingTheSetting(): void
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        $filesystem->write('a.example/x.file', 'x');
        $filesystem->write('b.example/y.file', 'y');
        $log = new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
        $settler = new FilesFolderSettler(new FilesFolderChoice($filesystem), $log);

        $this->assertSame(FilesFolderChoice::AMBIGUOUS, $settler->settle(['example.com'])->kind);
        $settler->settle(['example.com']);

        $this->assertCount(1, $log->lines);
        $this->assertStringContainsString('file_path_host', $log->lines[0]);
    }

    /** Catches: a lookup that fails being answered as a folder (the caller would keep it, or write to it). */
    public function testAFailedLookupIsLoggedAndDecidesNothing(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('listContents')->willThrowException(UnableToListContents::atLocation('', false, new \RuntimeException('outage')));
        $log = new class extends AbstractLogger {
            public int $count = 0;

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ++$this->count;
            }
        };

        $result = (new FilesFolderSettler(new FilesFolderChoice($filesystem), $log))->settle(['example.com']);

        $this->assertSame(FilesFolderChoice::FAILED, $result->kind);
        $this->assertNull($result->folder);
        $this->assertSame(1, $log->count);
    }
}
