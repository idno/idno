<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Translation\CatalogueMerge;
use Idno\Translation\LocaleNegotiator;
use Idno\Translation\PoFile;
use Idno\Translation\ShippedCatalogues;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Records that someone who reads a language has checked its translation (`X-Idno-Review: reviewed` in the header of each of its catalogues, the
 * core's and the plugins'), or, with `--machine`, that nobody has. Nothing else changes a catalogue's review state. Needs nothing of the site.
 *
 * Argument: the locale, such as `sw_KE`. Option: `--machine` records that the catalogues are machine
 * translated and not yet checked. Catalogues already in that state are left untouched. Exits 1 when the
 * locale is not one or has no catalogue.
 *
 * Examples:
 *
 *     composer console -- idno:translations:mark-reviewed sw_KE
 *     composer console -- idno:translations:mark-reviewed sw_KE --machine
 */
#[AsCommand('idno:translations:mark-reviewed', 'Marks a language\'s catalogues as checked by a native speaker (or, with --machine, as not)')]
final class TranslationsMarkReviewedCommand extends Command
{
    /**
     * @param string $projectDir The project's root folder, where the shipped catalogues are found
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
        parent::__construct();
    }

    /**
     * Declares the `locale` argument and the `--machine` option.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('locale', InputArgument::REQUIRED, 'The locale, such as sw_KE')
            ->addOption('machine', null, InputOption::VALUE_NONE, 'Mark the catalogues as machine translated and not yet checked');
    }

    /**
     * Writes the review state into the header of each of the locale's catalogues that is not already in it.
     *
     * @param  InputInterface  $input  The locale and the `--machine` option
     * @param  OutputInterface $output Where the result is reported
     * @return int Command::SUCCESS, or Command::FAILURE when the locale is not one or has no catalogue
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = $input->getArgument('locale');
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if (!is_string($locale) || preg_match(LocaleNegotiator::PATTERN, $locale) !== 1) {
            $errors->writeln('That is not a locale (try sw_KE).');

            return Command::FAILURE;
        }
        $state = $input->getOption('machine') ? CatalogueMerge::REVIEW_MACHINE : CatalogueMerge::REVIEW_REVIEWED;

        $changed = 0;
        $found = 0;
        foreach (ShippedCatalogues::domains($this->projectDir) as $domain) {
            $file = $domain->catalogue($locale);
            if (!is_file($file)) {
                continue;
            }
            ++$found;
            $catalogue = PoFile::parse((string) file_get_contents($file));
            if (($catalogue->headers['X-Idno-Review'] ?? '') === $state) {
                continue;
            }
            $headers = $catalogue->headers;
            $headers['X-Idno-Review'] = $state;
            file_put_contents($file, (new PoFile($headers, $catalogue->entries, $catalogue->headerComments))->render());
            ++$changed;
        }
        if ($found === 0) {
            $errors->writeln('There is no catalogue for ' . $locale . '.');

            return Command::FAILURE;
        }
        $output->writeln('Marked ' . $changed . ' of ' . $found . ' catalogues as ' . $state . '.');

        return Command::SUCCESS;
    }
}
