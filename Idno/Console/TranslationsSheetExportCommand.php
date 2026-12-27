<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Translation\CatalogueCheck;
use Idno\Translation\LocaleNegotiator;
use Idno\Translation\ReviewSheet;
use Idno\Translation\ShippedCatalogues;
use Idno\Translation\SheetCsv;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writes the review sheet of a language (every string of the core and the bundled plugins beside its translation as it stands, with an empty
 * column for corrections) as a CSV file that Excel, LibreOffice and Google Sheets open. Reads files only; needs nothing of the site.
 *
 * Arguments: the locale (`sw_KE`) and the file to write. Options: `--context` adds a column with the lines of
 * code around each string, and `--force` replaces a file that is already there (without it the command
 * refuses, because the file may hold someone's corrections). Send the sheet back through
 * `idno:translations:sheet-import`.
 *
 * Example:
 *
 *     composer console -- idno:translations:sheet-export sw_KE sw_KE.csv --context
 */
#[AsCommand('idno:translations:sheet-export', 'Writes a language\'s translations as a spreadsheet (CSV) for people to review')]
final class TranslationsSheetExportCommand extends Command
{
    /**
     * @param string $projectDir the project's root folder, where the shipped language catalogues are read from
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
        parent::__construct();
    }

    /** Declares the locale and file arguments and the `--context` and `--force` options. */
    protected function configure(): void
    {
        $this
            ->addArgument('locale', InputArgument::REQUIRED, 'The locale, such as sw_KE')
            ->addArgument('file', InputArgument::REQUIRED, 'Where to write the sheet, such as sw_KE.csv')
            ->addOption('context', null, InputOption::VALUE_NONE, 'Add a Context column: the lines of code around each string (for translators)')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Replace the file if it already exists');
    }

    /**
     * Writes the locale's review sheet to the file and reports how many rows it has and how many still lack a translation.
     * Fails, writing nothing, when the locale or file is invalid, the file exists without `--force`, or its folder is missing.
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
        if (!is_string($file) || $file === '') {
            $errors->writeln('Say where to write the sheet, such as ' . $locale . '.csv.');

            return Command::FAILURE;
        }
        if (is_dir($file)) {
            $errors->writeln($file . ' is a folder: give the name of the file to write.', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }
        if (file_exists($file) && !$input->getOption('force')) {
            $errors->writeln($file . ' is already there, and may hold someone\'s corrections. Choose another name, or add --force to replace it.', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }
        if (!is_dir(dirname($file))) {
            $errors->writeln('The folder ' . dirname($file) . ' does not exist.', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }

        $csv = (new ReviewSheet(new CatalogueCheck()))->export(ShippedCatalogues::domains($this->projectDir), $locale, (bool) $input->getOption('context'));
        if (file_put_contents($file, $csv) === false) {
            $errors->writeln('Could not write ' . $file . '.', OutputInterface::OUTPUT_PLAIN);

            return Command::FAILURE;
        }

        $rows = SheetCsv::read($csv);
        $empty = count(array_filter(array_slice($rows, 1), static fn (array $row): bool => ($row[3] ?? '') === ''));
        $output->writeln('Wrote ' . (count($rows) - 1) . ' rows to ' . $file . ' (' . $empty . ' without a translation yet).', OutputInterface::OUTPUT_PLAIN);

        return Command::SUCCESS;
    }
}
