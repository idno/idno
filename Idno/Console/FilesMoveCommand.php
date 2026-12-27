<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Config\BootConfig;
use Idno\Core\Config;
use Idno\Exceptions\TechnicalException;
use Idno\Storage\Files\FilesMover;
use Idno\Storage\Files\FilesMoveResult;
use Idno\Storage\Files\FilesMoveTarget;
use Idno\Storage\Files\FilesPlace;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Upgrade\References\UnresolvedReferences;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * `idno:files:move --to=<uploadpath> [--dry-run] [--delete-source --yes]`: copies the files of this site from the store the site is set up with
 * (`uploadpath`: a directory, or `s3://bucket/prefix/`) to another, in the same folder under the same paths, and checks every object it wrote
 * (`Idno\Storage\Files\FilesMover`: what is walked, how an object that is already there is told, how a copy is verified, what `--delete-source` removes).
 * It changes no setting: it says at the end which lines of `config.ini` make the site use the new store.
 *
 * The target is a directory (an absolute path) or `s3://bucket/prefix/`. Its object storage settings are the site's `aws_*` ones, or the
 * environment variables `IDNO_TARGET_AWS_KEY`, `_SECRET`, `_ENDPOINT`, `_REGION`, `_PATH_STYLE`, `_ACL` (`FilesMoveTarget`): there is no option
 * for a secret. It works both ways (to object storage and back) and from a directory to a directory. It refuses a target that is the source or
 * is inside it or holds it. The site may keep running: files uploaded during the run are carried by running it again.
 *
 * `--delete-source` removes a file from the source only after both its objects are verified on the target, and needs `--yes` as the other
 * destructive commands do (`idno:upgrade --drop-legacy --yes`); it is not run with `--dry-run`, which writes and deletes nothing.
 *
 * Exit codes: 0 when everything that was to be done is done and verified, 1 when an object failed, did not match, or the source or the target could
 * not be used (or the legacy application is not there), 2 for arguments it refuses. Its text is English, like the other `Idno/Console/` commands.
 *
 * Example, a first look and then the copy to a bucket:
 *
 *     composer console -- idno:files:move --to=s3://my-bucket/uploads/ --dry-run
 *     composer console -- idno:files:move --to=s3://my-bucket/uploads/
 */
#[AsCommand(name: 'idno:files:move', description: 'Copies the site\'s uploaded files to another store (a directory or S3), verifying each one')]
final class FilesMoveCommand extends Command
{
    /** The other folders of the upload directory that are named */
    private const OTHER_FOLDERS = 10;

    /**
     * Takes the site's file store, configuration, log, boot configuration and the environment the target's settings are read from.
     *
     * @param \Closure(): FilesystemOperator $source the store the site is set up with
     * @param \Closure(): Config             $config the site's configuration, for the folder of its files (`getFileBaseDirName()`)
     * @param \Closure(): LoggerInterface    $logger the site's log: one line says how the run ended
     * @param array<array-key, mixed>|null   $environment the process environment, where the target's own settings are read (null: `getenv()`)
     */
    public function __construct(
        #[AutowireServiceClosure(FilesystemOperator::class)]
        private readonly \Closure $source,
        #[AutowireServiceClosure(Config::class)]
        private readonly \Closure $config,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
        private readonly BootConfig $bootConfig,
        private readonly ?array $environment = null,
    )
    {
        parent::__construct();
    }

    /** Declares `--to`, `--dry-run`, `--delete-source` and `--yes`, and the help text that explains the target's environment settings. */
    protected function configure(): void
    {
        $this
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Where the files go: an absolute directory, or s3://bucket/prefix/ (the target\'s own S3 settings: IDNO_TARGET_AWS_* variables)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Say what would be copied (reads both stores, writes nothing)')
            ->addOption('delete-source', null, InputOption::VALUE_NONE, 'Remove each file from the source once it is verified on the target (needs --yes; this cannot be undone)')
            ->addOption('yes', null, InputOption::VALUE_NONE, 'With --delete-source: really remove them')
            ->setHelp(
                "Copies every stored file of this site (its bytes and its metadata) from the store the site uses now to another one, under the same\n"
                . "paths, and reads each object back to check it. Nothing is removed unless you ask (--delete-source --yes), and nothing is changed in\n"
                . "the site's settings: at the end the command prints the lines of config.ini to change.\n\n"
                . "It is safe to run again, and to run while the site is up: what is already on the target is left, and files uploaded during a run are\n"
                . "carried by the next one. Run it once more after you have stopped uploads, before you change config.ini.\n\n"
                . "The S3 settings of the site (aws_*) are used for an s3:// target. A target on another account or service is described by the\n"
                . "environment, never by an option (a secret on the command line is shown to everyone on the machine):\n\n"
                . "  IDNO_TARGET_AWS_KEY, IDNO_TARGET_AWS_SECRET, IDNO_TARGET_AWS_ENDPOINT, IDNO_TARGET_AWS_REGION,\n"
                . "  IDNO_TARGET_AWS_PATH_STYLE, IDNO_TARGET_AWS_ACL\n\n"
                . "When any of KEY, SECRET or ENDPOINT is set, none of the site's aws_* settings is used for the target.\n\n"
                . "  idno:files:move --to=s3://my-bucket/uploads/ --dry-run\n"
                . "  idno:files:move --to=s3://my-bucket/uploads/\n"
                . "  idno:files:move --to=/var/www/uploads/\n"
                . "  idno:files:move --to=s3://my-bucket/uploads/ --delete-source --yes",
            );
    }

    /** Resolves and checks the target, copies and verifies the files, prints the summary and, on success, the steps to switch the site over. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error  = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $dryRun = (bool) $input->getOption('dry-run');
        $delete = (bool) $input->getOption('delete-source');
        $place  = $input->getOption('to');

        $refusal = $this->refusal($place, $delete, (bool) $input->getOption('yes'), $dryRun);
        $target  = null;
        if ($refusal === null) {
            try {
                $target = FilesMoveTarget::resolve((string) $place, $this->bootConfig->all(), $this->environment ?? getenv());
            } catch (TechnicalException $e) {
                $refusal = $e->getMessage();
            }
        }
        $source = FilesPlace::fromConfig($this->bootConfig->all());
        if ($refusal === null && $target !== null) {
            if ($source->sameAs($target->place)) {
                $refusal = 'The target is the place the site already uses (' . $source->describe() . '): nothing to move.';
            } elseif ($source->overlaps($target->place)) {
                $refusal = 'The target (' . $target->place->describe() . ') and the site\'s files (' . $source->describe() . ') are one inside the other: the copy would read what it writes.';
            }
        }
        if ($refusal !== null) {
            $error->writeln('<error>' . OutputFormatter::escape($refusal) . '</error> Nothing was done.');

            return Command::INVALID;
        }

        try {
            // A dry run writes nothing at all, not even the site's own decision about its files folder
            $config = ($this->config)();
            $folder = trim((string) ($dryRun ? $config->getFileBaseDirNameWithoutSettling() : $config->getFileBaseDirName()), '/');
        } catch (\Throwable $e) {
            $error->writeln('<error>The folder of the site\'s files could not be found (' . OutputFormatter::escape(FilesMover::describe($e)) . ').</error> Nothing was done.');

            return Command::FAILURE;
        }
        if ($folder === '' || str_contains($folder, '..') || preg_match('/[\x00-\x1f\x7f]/', $folder) === 1) {
            $error->writeln('<error>The site has no usable folder for its files (its name is empty or holds ".." or a control character): set file_path_host.</error> Nothing was done.');

            return Command::FAILURE;
        }

        try {
            $from = ($this->source)();
        } catch (\Throwable $e) {
            $error->writeln('<error>The store the site uses could not be opened (' . OutputFormatter::escape(FilesMover::describe($e)) . ').</error> Nothing was done.');

            return Command::FAILURE;
        }
        try {
            $destination = FilesystemFactory::fromConfig($target->config);
        } catch (TechnicalException $e) {
            $error->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error> Nothing was done.');

            return Command::INVALID;
        } catch (\Throwable $e) {
            $error->writeln('<error>The target could not be opened (' . OutputFormatter::escape(FilesMover::describe($e)) . ').</error> Nothing was done.');

            return Command::FAILURE;
        }

        $verbose = $output->isVerbose();
        $this->line($output, ($dryRun ? 'Dry run: nothing is written or removed. ' : '') . 'Moving the files in the folder "' . UnresolvedReferences::printable($folder, 200) . '"');
        $this->line($output, '  from: ' . $source->describe() . ($source->service() !== '' ? ' (service ' . UnresolvedReferences::printable($source->service(), 200) . ')' : ''));
        $this->line($output, '  to:   ' . $target->place->describe() . ($target->place->service() !== '' ? ' (service ' . UnresolvedReferences::printable($target->place->service(), 200) . ')' : ''));

        if ($delete && !$dryRun) {
            $this->line($output, 'Each file verified on the target is removed from the source: the site, which still uses the source, cannot show it until config.ini names the target.');
        }
        $mover = new FilesMover(
            $from,
            $destination,
            $folder,
            $dryRun,
            $delete && !$dryRun,
            fn (FilesMoveResult $so) => $this->line($output, '  ' . $so->objects . ' objects looked at (' . self::size($so->bytesSeen) . '): ' . ($dryRun ? $so->wouldCopy . ' to copy' : $so->copied . ' copied') . ', ' . $so->alreadyThere . ' already there'),
            $verbose ? fn (string $line) => $this->line($output, '  ' . UnresolvedReferences::printable($line, 400)) : null,
        );
        $result = $mover->run();

        $this->summary($output, $error, $result, $folder, $dryRun, $delete);
        $others = $this->otherFolders($from, $folder);
        if ($others !== []) {
            $this->line($output, 'Other folders in the upload directory, not touched: ' . implode(', ', array_map(static fn (string $name): string => UnresolvedReferences::printable($name, 80), array_slice($others, 0, self::OTHER_FOLDERS))) . (count($others) > self::OTHER_FOLDERS ? ', ...' : ''));
        }
        if ($result->sameStore) {
            $error->writeln('<error>The target is the store the site uses, under another name</error> (a marker written to the target was found on the source). Nothing was removed. Give a place that is not the one the site uses.', OutputInterface::OUTPUT_PLAIN);
        } elseif (!$result->ok()) {
            $error->writeln('<error>The move did not finish cleanly.</error> Nothing on the source was removed that was not verified on the target. ' . ($result->objects === 0 ? 'Nothing was found to move: check the folder (file_path_host) and run the command again. ' : '') . ($result->keptChanged > 0 ? 'Files changed while they were moved, so the target does not hold their latest version: run the command again before changing config.ini. ' : '') . 'Fix what is listed above and run the command again: it carries on where it stopped.', OutputInterface::OUTPUT_PLAIN);
        } elseif (!$dryRun) {
            $this->nextSteps($output, $target, $folder, $delete);
        }
        $this->log($result, $dryRun);

        return $result->ok() ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Why the arguments are refused, or null.
     */
    private function refusal(mixed $to, bool $delete, bool $yes, bool $dryRun): ?string
    {
        if (!is_string($to) || trim($to) === '') {
            return 'Give the place the files go to with --to=<directory or s3://bucket/prefix/>.';
        }
        if ($yes && !$delete) {
            return '--yes is only for --delete-source.';
        }
        if ($delete && !$yes && !$dryRun) {
            return '--delete-source removes the site\'s files from the store it uses now, and cannot be undone: add --yes to say you mean it (and have a copy you can trust).';
        }

        return null;
    }

    /**
     * Prints what the run found, copied, removed and failed, the objects that need a look, and the errors on the error stream.
     */
    private function summary(OutputInterface $output, OutputInterface $error, FilesMoveResult $result, string $folder, bool $dryRun, bool $delete): void
    {
        $this->line($output, 'Looked at ' . $result->objects . ' objects (' . self::size($result->bytesSeen) . '): ' . $result->pairs . ' files (bytes and metadata), ' . $result->orphanFiles . ' bytes with no metadata, ' . $result->orphanData . ' metadata with no bytes, ' . $result->others . ' objects that are not stored files.');
        if ($result->objects === 0 && $result->listingFailed === null && !$result->sameStore) {
            $this->line($output, 'The store holds nothing in the folder "' . UnresolvedReferences::printable($folder, 200) . '". If the site\'s files are in another folder of the upload directory, set file_path_host to its name.');
        }
        if ($dryRun) {
            $this->line($output, 'Would copy ' . $result->wouldCopy . ' objects (' . self::size($result->bytesToCopy) . '), ' . $result->wouldReplace . ' of them over a different object on the target; ' . $result->alreadyThere . ' are already there (' . self::size($result->bytesThere) . ').');
        } else {
            $this->line($output, 'Copied and verified ' . $result->copied . ' objects (' . self::size($result->bytesCopied) . '), ' . $result->replaced . ' of them over a different object on the target; ' . $result->alreadyThere . ' were already there and the same (' . self::size($result->bytesThere) . ').');
        }
        if ($delete) {
            $this->line($output, $dryRun ? 'Nothing is removed in a dry run.' : 'Removed from the source: ' . $result->deleted . ' files; kept because they changed during the move: ' . $result->keptChanged . '.');
        }
        if ($result->vanished > 0) {
            $this->line($output, $result->vanished . ' objects were removed by the site while the move ran, and were left out.');
        }
        foreach (['bytes with no metadata' => 'Bytes with no metadata (copied; they may be an upload still under way, so they are never removed from the source)', 'metadata with no bytes' => 'Metadata with no bytes (copied, never removed from the source)', 'others' => 'Objects that are not stored files (copied, never removed from the source)'] as $kind => $heading) {
            $this->names($output, $result, $kind, $heading);
        }
        $this->names($error, $result, 'kept: changed during the move', 'Files kept on the source because they changed during the move: run the command again');
        if ($result->mismatched > 0) {
            $error->writeln('<error>' . $result->mismatched . ' objects did not read back the same as the source: they were removed from the target and the source was kept.</error>', OutputInterface::OUTPUT_PLAIN);
            $this->names($error, $result, 'did not match', 'Did not match');
        }
        if ($result->failed > 0) {
            $error->writeln('<error>' . $result->failed . ' objects failed.</error>', OutputInterface::OUTPUT_PLAIN);
            $this->names($error, $result, 'failed', 'Failed');
        }
        if ($result->deleteFailed > 0) {
            $error->writeln('<error>' . $result->deleteFailed . ' files could not be removed from the source.</error>', OutputInterface::OUTPUT_PLAIN);
            $this->names($error, $result, 'could not be deleted from the source', 'Not removed');
        }
        $this->names($error, $result, 'could not be removed from the target', 'Bad copies that could not be removed from the target (remove them by hand)');
        if ($result->aborted) {
            $error->writeln('<error>The move stopped after ' . FilesMover::MOST_FAILURES_IN_A_ROW . ' objects in a row failed: the source or the target is probably not usable.</error>', OutputInterface::OUTPUT_PLAIN);
        }
        if ($result->listingFailed !== null) {
            $error->writeln('<error>The files of the site could not be listed in the store it uses (' . UnresolvedReferences::printable($result->listingFailed, 300) . ').</error>', OutputInterface::OUTPUT_PLAIN);
        }
    }

    /**
     * Prints a heading and the names of the objects of one kind that the result recorded (a limited number), if there are any.
     */
    private function names(OutputInterface $output, FilesMoveResult $result, string $kind, string $heading): void
    {
        $names = $result->names($kind);
        if ($names === []) {
            return;
        }
        $output->writeln($heading . ':', OutputInterface::OUTPUT_PLAIN);
        foreach ($names as $name) {
            $output->writeln('  ' . UnresolvedReferences::printable($name, 400), OutputInterface::OUTPUT_PLAIN);
        }
        $output->writeln('  (the first ' . FilesMoveResult::MOST_NAMES . ' are named)', OutputInterface::OUTPUT_PLAIN);
    }

    /**
     * Prints the numbered steps for switching the site to the new store, which differ when the run removed the old files.
     */
    private function nextSteps(OutputInterface $output, FilesMoveTarget $target, string $folder, bool $deleted): void
    {
        $this->line($output, '');
        $this->line($output, 'Every object written was read back and matches. To use the new store:');
        if ($deleted) {
            $this->line($output, '  1. The files that were verified are gone from the old store, which the site still uses. Keep the site stopped (the web server answering 503 for it, or PHP stopped) until step 2 is done.');
        } else {
            $this->line($output, '  1. Stop the site, so that nothing is uploaded or changed from here on: have the web server answer 503 for it, or stop PHP (for example PHP-FPM). Then run this command again. It copies what was uploaded since, and it must end with exit status 0 before you go on.');
        }
        $this->line($output, '  2. In configuration/config.ini (or, if the site is set up with environment variables, in the environment: IDNO_UPLOAD_PATH, which takes the place of the IDNO_AWS_S3_* group), set:');
        foreach ($target->iniLines() as $line) {
            $this->line($output, '       ' . $line);
        }
        if ($target->place->isObjectStorage()) {
            $credentials = $target->ownService
                ? '     and aws_key and aws_secret to the credentials you gave in IDNO_TARGET_AWS_KEY and IDNO_TARGET_AWS_SECRET (they are not shown), and remove any other aws_* setting the site had.'
                : '     (aws_key and aws_secret stay as the site has them: the target uses the same account.)';
            $this->line($output, $credentials);
        } else {
            $this->line($output, '     and remove the aws_* settings: a directory does not use them.');
        }
        $this->line($output, '  3. Leave file_path_host alone: it is the name of the folder inside the store ("' . UnresolvedReferences::printable($folder, 200) . '"), which is the same in the new one. Nothing else refers to where the files are: the site finds a file by its id.');
        $this->line($output, '  4. Start the site again.');
        $this->line($output, '  5. Open the Diagnostics page (Site Configuration, then Diagnostics) and look at a few posts with pictures.');
        $this->line($output, $deleted ? '  Nothing is left to remove: this run removed the old files.' : '  6. Only then, if you want to, delete the old files by hand. (As another way, with the site stopped, the last run of this command can remove them itself: add --delete-source --yes to it, and change config.ini before you start the site.)');
    }

    /**
     * Lists the other folders in the upload directory, so the person can see where files might be.
     *
     * @return list<string> the other folders of the upload directory (at most one more than OTHER_FOLDERS, so the caller can say there are more)
     */
    private function otherFolders(FilesystemOperator $store, string $folder): array
    {
        $names = [];
        try {
            foreach ($store->listContents('', false) as $item) {
                $name = basename($item->path());
                if ($item instanceof DirectoryAttributes && $name !== $folder) {
                    $names[] = $name;
                    if (count($names) > self::OTHER_FOLDERS) {
                        break;
                    }
                }
            }
        } catch (FilesystemException) {
            return [];
        }
        sort($names);

        return $names;
    }

    /**
     * Writes one line to the site's log saying how the run ended: as a warning when the result is not ok, otherwise as information.
     */
    private function log(FilesMoveResult $result, bool $dryRun): void
    {
        try {
            $line = 'idno:files:move' . ($dryRun ? ' (dry run)' : '') . ': ' . $result->objects . ' objects looked at, ' . $result->copied . ' copied, ' . $result->alreadyThere . ' already there, ' . $result->mismatched . ' did not match, ' . $result->failed . ' failed, ' . $result->deleted . ' files removed from the source.';
            $result->ok() ? ($this->logger)()->info($line) : ($this->logger)()->warning($line);
        } catch (\Throwable) {
            // The log is for the record: a run is not lost for it
        }
    }

    /**
     * Writes one plain line to the output, without formatting tags being interpreted.
     */
    private function line(OutputInterface $output, string $text): void
    {
        $output->writeln($text, OutputInterface::OUTPUT_PLAIN);
    }

    /**
     * Turns a number of bytes into text in the largest unit it fills, such as `1.5 MB`.
     */
    private static function size(int $bytes): string
    {
        foreach (['TB' => 1099511627776, 'GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return round($bytes / $size, 1) . ' ' . $unit;
            }
        }

        return $bytes . ' bytes';
    }
}
