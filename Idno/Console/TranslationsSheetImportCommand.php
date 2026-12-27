<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Translation\CatalogueCheck;
use Idno\Translation\LocaleNegotiator;
use Idno\Translation\ReviewSheet;
use Idno\Translation\ShippedCatalogues;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads a review sheet that came back and writes its corrections into the language's catalogues: the rows whose "Your correction" is filled
 * in, for a string the catalogue has, passing the same checks every catalogue passes. Prints how many were taken and each row that was not,
 * and exits 1 if any was not. Never marks a language as reviewed (that is `idno:translations:mark-reviewed`). Reads and writes files only.
 *
 * Arguments: the locale (`sw_KE`) and the CSV file that came back. A sheet larger than
 * `ReviewSheet::MAX_BYTES` is refused. If a catalogue cannot be written part way through, earlier ones
 * keep their corrections: run the import again, and corrections already taken are skipped.
 *
 * Example:
 *
 *     composer console -- idno:translations:sheet-import sw_KE sw_KE-corrected.csv
 */
#[AsCommand('idno:translations:sheet-import', 'Takes the corrections of a returned review sheet into a language\'s translations')]
final class TranslationsSheetImportCommand extends Command
{
    /**
     * @param string $projectDir The project's root directory, where the shipped translation catalogues are
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
        parent::__construct();
    }

    /**
     * Declares the `locale` and `file` arguments.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('locale', InputArgument::REQUIRED, 'The locale, such as sw_KE')
            ->addArgument('file', InputArgument::REQUIRED, 'The sheet that came back (CSV)');
    }

    /**
     * Reads the returned review sheet and takes its corrections into the language's catalogues.
     *
     * @return int Command::SUCCESS when every correction was taken, Command::FAILURE when the locale or file is not usable, a catalogue cannot be written,
     *             or any correction was refused
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = $input->getArgument('locale');
        $file = $input->getArgument('file');
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if (!is_string($locale) || preg_match(LocaleNegotiator::PATTERN, $locale) !== 1) {
            $errors->writeln('That is not a locale (try sw_KE).');

            return Command::FAILURE;
        }
        if (!is_string($file) || !is_file($file) || !is_readable($file)) {
            $errors->writeln('There is no sheet to read at ' . (is_string($file) ? $file : '(no file)') . '.', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }
        if ((int) filesize($file) > ReviewSheet::MAX_BYTES) {
            $errors->writeln($file . ' is too large to be a review sheet (more than ' . (ReviewSheet::MAX_BYTES / 1048576) . ' MB).', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }

        try {
            $result = (new ReviewSheet(new CatalogueCheck()))->import(
                ShippedCatalogues::domains($this->projectDir),
                $locale,
                (string) file_get_contents($file),
                ShippedCatalogues::sameAsEnglish($this->projectDir, $locale),
            );
        } catch (\InvalidArgumentException $e) {
            $errors->writeln($file . ': ' . $e->getMessage(), OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        } catch (\RuntimeException $e) {
            $errors->writeln('A catalogue could not be written (' . $e->getMessage() . '). Some catalogues may already have been updated: run the import again once it is fixed; corrections that are already there are skipped.', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }

        foreach ($result['refused'] as $refusal) {
            $output->writeln($refusal, OutputInterface::OUTPUT_PLAIN);
        }
        $output->writeln($result['applied'] . ' correction' . ($result['applied'] === 1 ? '' : 's') . ' taken' . ($result['refused'] === [] ? '.' : ', ' . count($result['refused']) . ' not taken (listed above).'));

        return $result['refused'] === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
