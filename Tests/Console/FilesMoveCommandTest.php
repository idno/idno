<?php

declare(strict_types=1);

namespace Tests\Console;

use Idno\Config\BootConfig;
use Idno\Console\Application;
use Idno\Console\FilesMoveCommand;
use Idno\Core\Idno;
use Idno\Storage\Files\FileStore;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Unit\Storage\Files\TamperedFilesystem;

/**
 * `idno:files:move`: a site owner moves the site's files to another place and expects every file there, byte for byte; a second run to carry on
 * from where an interrupted one stopped without copying it all again; nothing removed from the old place unless asked, and never a file whose copy
 * was bad. The two stores are directories (the command is built by hand over a source and a site folder), as in the other command tests.
 */
final class FilesMoveCommandTest extends TestCase
{
    private const FOLDER = 'example.com';

    /** @var list<string> */
    private array $directories = [];

    /** Removes the temporary directories the test made. */
    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            if (is_dir($directory)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($directory);
            }
        }
    }

    /** Returns the path of a new temporary directory (made unless `$make` is false) that is removed after the test. */
    private function directory(bool $make = true): string
    {
        $directory = sys_get_temp_dir() . '/idno-files-move-test-' . bin2hex(random_bytes(6));
        if ($make) {
            mkdir($directory);
        }

        return $this->directories[] = $directory;
    }

    /**
     * Builds the move command over a source store holding a number of files, with a stand-in site configuration, ready to run.
     *
     * @param int           $files       How many files to store in the source (each a different size, with its metadata).
     * @param \Closure|null $onRead      Called by the source store on each read; see `TamperedFilesystem`.
     * @param \Closure|null $onList      Called by the source store when a listing is asked for; see `TamperedFilesystem`.
     * @param array<array-key, mixed> $environment The environment variables the command sees.
     *
     * @return array{0: CommandTester, 1: string, 2: TamperedFilesystem, 3: object} The tester, the source's directory, the source store, and the
     *         stand-in configuration (whose `settled` flag says whether the site was asked to keep its files folder).
     */
    private function site(int $files, ?\Closure $onRead = null, ?\Closure $onList = null, array $environment = []): array
    {
        $root   = $this->directory();
        $source = new TamperedFilesystem(new LocalFilesystemAdapter($root), null, $onRead, $onList);
        for ($n = 1; $n <= $files; ++$n) {
            (new FileStore($source, self::FOLDER))->storeAs(substr(md5('file' . $n), 0, 32), TamperedFilesystem::stream(random_bytes(500 * $n)), ['filename' => 'f' . $n . '.bin', 'access' => 'PUBLIC']);
        }
        $config  = new class {
            public bool $settled = false;

            /** The files folder name, as asked for by a site that is going to keep it: records that it was asked. */
            public function getFileBaseDirName(): string
            {
                $this->settled = true;

                return 'example.com';
            }

            /** The files folder name, asked for without the site keeping it: leaves `settled` false. */
            public function getFileBaseDirNameWithoutSettling(): string
            {
                return 'example.com';
            }
        };
        $command = new FilesMoveCommand(static fn () => $source, static fn () => $config, static fn () => new NullLogger(), new BootConfig(['uploadpath' => $root . '/'], false), $environment);

        return [new CommandTester($command), $root, $source, $config];
    }

    /**
     * Reads every file under a directory.
     *
     * @return array<string, string> every file under a directory, by its path below it
     */
    private function tree(string $directory): array
    {
        $found = [];
        if (!is_dir($directory)) {
            return $found;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile()) {
                $found[substr($file->getPathname(), strlen($directory) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * Runs the command with the given options, capturing its error output apart from its output.
     *
     * @param array<string, mixed> $options The command's arguments and options, as `CommandTester::execute()` takes them.
     *
     * @return array{0: int, 1: string, 2: string} The exit code, what the command printed, and what it printed as errors.
     */
    private function invoke(CommandTester $tester, array $options, bool $verbose = false): array
    {
        $exit = $tester->execute($options, ['capture_stderr_separately' => true] + ($verbose ? ['verbosity' => \Symfony\Component\Console\Output\OutputInterface::VERBOSITY_VERBOSE] : []));

        return [$exit, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    public function testEveryFileAndItsMetadataArriveAndAnInterruptedMoveContinues(): void
    {
        [$tester, $root] = $this->site(4);
        $target = $this->directory(false);

        [$exit] = $this->invoke($tester, ['--to' => $target]);

        $this->assertSame(0, $exit);
        $this->assertCount(8, $this->tree($target . '/' . self::FOLDER), 'the bytes and the metadata of all four files');
        $this->assertSame($this->tree($root), $this->tree($target), 'the same paths, byte for byte');

        // An interrupted move: one file lost its metadata, another has half its bytes, and the rest is as the first run left it
        $paths = array_keys($this->tree($target));
        unlink($target . '/' . $paths[1]);
        file_put_contents($target . '/' . $paths[2], 'half');
        $untouched = $paths[6];
        touch($target . '/' . $untouched, 946684800);

        [$exit] = $this->invoke($tester, ['--to' => $target]);

        $this->assertSame(0, $exit);
        $this->assertSame($this->tree($root), $this->tree($target), 'the second run finished the job');
        $this->assertSame(946684800, filemtime($target . '/' . $untouched), 'what was already there was not copied again');
    }

    public function testNothingIsDeletedUnlessAsked(): void
    {
        [$tester, $root] = $this->site(2);
        $before = $this->tree($root);
        $target = $this->directory(false);

        $this->assertSame(0, $this->invoke($tester, ['--to' => $target])[0]);
        $this->assertSame($before, $this->tree($root), 'a plain run leaves the source as it was');

        $other = $this->directory(false);
        $this->assertSame(2, $this->invoke($tester, ['--to' => $other, '--delete-source' => true])[0], 'deleting needs --yes as the other destructive commands do');
        $this->assertSame(2, $this->invoke($tester, ['--to' => $other, '--yes' => true])[0], '--yes alone means nothing');
        $this->assertSame($before, $this->tree($root));
        $this->assertFileDoesNotExist($other, 'a refused run does not make the target');
    }

    public function testASourceFileIsRemovedOnlyOnceItIsOnTheTarget(): void
    {
        [$tester, $root, $source] = $this->site(3);
        $source->write(self::FOLDER . '/notes.txt', 'not a stored file');
        $target = $this->directory(false);

        [$exit] = $this->invoke($tester, ['--to' => $target, '--delete-source' => true, '--yes' => true]);

        $this->assertSame(0, $exit);
        $this->assertCount(7, $this->tree($target), 'both objects of three files, and the stray object');
        $this->assertSame([self::FOLDER . '/notes.txt'], array_keys($this->tree($root)), 'the files are gone from the source and what is not a stored file stays');
        $this->assertSame('not a stored file', $this->tree($target)[self::FOLDER . '/notes.txt'], 'and it was copied');
    }

    public function testACopyThatDoesNotMatchIsReportedAndTheSourceKept(): void
    {
        // The source answers differently the second time it is read: what was copied is not what is there
        [$tester, $root] = $this->site(2, static function (string $path, int $read) {
            return str_ends_with($path, '.file') && $read === 2 ? TamperedFilesystem::stream('not the same bytes') : null;
        });
        $before = $this->tree($root);
        $target = $this->directory(false);

        [$exit, , $errors] = $this->invoke($tester, ['--to' => $target, '--delete-source' => true, '--yes' => true]);

        $this->assertSame(1, $exit);
        $this->assertNotSame('', $errors);
        $this->assertSame($before, $this->tree($root), 'nothing was removed from the source');
        $this->assertSame([], $this->tree($target), 'the bad copies are not left on the target');
    }

    public function testAnUnreadableSourceIsAClearErrorAndNothingIsWritten(): void
    {
        $down = false;
        [$tester] = $this->site(1, null, static function () use (&$down): void {
            if ($down) {
                throw UnableToListContents::atLocation('example.com', true, new \RuntimeException('connection refused'));
            }
        });
        $down   = true;
        $target = $this->directory(false);

        [$exit, , $errors] = $this->invoke($tester, ['--to' => $target]);

        $this->assertSame(1, $exit);
        $this->assertNotSame('', $errors, 'the reason is on the error output');
        $this->assertSame([], $this->tree($target));
    }

    public function testATargetThatIsTheSourceOrInsideItIsRefusedBeforeAnythingIsDone(): void
    {
        [$tester, $root] = $this->site(1);
        $before = $this->tree($root);

        $this->assertSame(2, $this->invoke($tester, ['--to' => $root])[0]);
        $this->assertSame(2, $this->invoke($tester, ['--to' => $root . '/'])[0]);
        $this->assertSame(2, $this->invoke($tester, ['--to' => $root . '/inside'])[0]);
        $this->assertSame(2, $this->invoke($tester, ['--to' => dirname($root)])[0], 'a directory that holds the source');
        $this->assertSame(2, $this->invoke($tester, [])[0], 'no --to');
        $this->assertSame(2, $this->invoke($tester, ['--to' => 'relative/path'])[0]);
        $this->assertSame($before, $this->tree($root));
        $this->assertDirectoryDoesNotExist($root . '/inside');
    }

    public function testADryRunWritesAndRemovesNothing(): void
    {
        [$tester, $root, , $config] = $this->site(2);
        $before = $this->tree($root);
        $target = $this->directory(false);

        [$exit] = $this->invoke($tester, ['--to' => $target, '--dry-run' => true, '--delete-source' => true]);

        $this->assertSame(0, $exit);
        $this->assertFalse($config->settled, 'the dry run did not make the site decide and keep its files folder');
        $this->assertSame($before, $this->tree($root));
        $this->assertDirectoryDoesNotExist($target, 'the target was not even made');
    }

    public function testTheSecretOfTheTargetIsNeverPrintedAndTheSitesKeyStaysWithTheSite(): void
    {
        [$tester] = $this->site(0, null, null, ['IDNO_TARGET_AWS_KEY' => 'AKIATARGETKEY123', 'IDNO_TARGET_AWS_SECRET' => 'target-secret-value-456', 'IDNO_TARGET_AWS_ENDPOINT' => 'https://objects.target.example']);

        [$exit, $output, $errors] = $this->invoke($tester, ['--to' => 's3://new-bucket/files/', '--dry-run' => true], true);

        $this->assertSame(1, $exit, 'a folder with nothing in it is not a clean run');
        foreach (['AKIATARGETKEY123', 'target-secret-value-456'] as $secret) {
            $this->assertStringNotContainsString($secret, $output . $errors);
        }

        // A key without its secret is refused, and the refusal names no value
        [$half] = $this->site(0, null, null, ['IDNO_TARGET_AWS_KEY' => 'AKIAHALFKEY789']);
        [$exit, $output, $errors] = $this->invoke($half, ['--to' => 's3://new-bucket/files/', '--dry-run' => true]);
        $this->assertSame(2, $exit);
        $this->assertStringNotContainsString('AKIAHALFKEY789', $output . $errors);
    }

    public function testTheRunsEndSaysWhichLinesOfConfigIniToChange(): void
    {
        [$tester] = $this->site(1);
        $target = $this->directory(false);

        [$exit, $output] = $this->invoke($tester, ['--to' => $target]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("uploadpath = '" . $target . "/'", $output);
        $this->assertStringContainsString('file_path_host', $output);
    }

    public function testItRunsOverTheSitesOwnStoreFromTheConsole(): void
    {
        $kernel = Idno::container()->get('kernel');
        $this->assertInstanceOf(\Idno\Kernel::class, $kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);
        $target = $this->directory(false);

        $tester = new ApplicationTester($application);
        $exit   = $tester->run(['command' => 'idno:files:move', '--to' => $target, '--dry-run' => true]);

        $this->assertContains($exit, [0, 1], $tester->getDisplay() . ' (1 when the rig\'s folder holds no file)');
        $this->assertDirectoryDoesNotExist($target, 'a dry run on the site\'s own store writes nothing');
    }
    public function testARunOverAFolderThatHoldsNothingIsNotASuccessAndDoesNotTellTheOwnerToSwitch(): void
    {
        [$tester] = $this->site(0);
        $target = $this->directory(false);

        [$exit, $output] = $this->invoke($tester, ['--to' => $target]);

        $this->assertSame(1, $exit);
        $this->assertStringNotContainsString('uploadpath =', $output, 'the switch is not offered after a run that moved nothing');
    }

    public function testADryRunDoesNotSettleTheFilesFolderOfTheSiteAsItsOwnBookkeeping(): void
    {
        $pool   = Idno::container()->get(\Psr\Cache\CacheItemPoolInterface::class);
        $config = new \Idno\Core\Config(new BootConfig(['url' => 'https://dry-run-folder.example/'], false));
        $key    = 'idno_files_folder_none_' . md5($config->pathHost());
        $pool->deleteItem($key);
        $stored = Idno::site()->db()->getAnyRecord('config');

        try {
            $folder = $config->getFileBaseDirNameWithoutSettling();

            $this->assertNotSame('', (string) $folder);
            $this->assertFalse($pool->hasItem($key), 'no cache item was written');
            $this->assertEquals($stored, Idno::site()->db()->getAnyRecord('config'), 'no setting was stored');
        } finally {
            $pool->deleteItem($key);
        }
    }
}
