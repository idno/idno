<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Translation\LocaleNegotiator;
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
 * Checks the catalogues that ship with Idno (the core's and the bundled plugins') for what would break a page or its markup: placeholders,
 * tags, plural forms, the header, strings missing or left over. Prints each problem on a line of its own and exits 1 if there is one.
 * Needs nothing of the site: it reads files.
 *
 * Argument: an optional locale such as `fr_FR`; without one every language is checked. Option: `--complete`
 * also fails on strings that are untranslated or marked fuzzy, which is what a release needs. Exits 1 on
 * a problem or when the locale is not one.
 *
 * Examples:
 *
 *     composer console -- idno:translations:check
 *     composer console -- idno:translations:check fr_FR --complete
 */
#[AsCommand('idno:translations:check', 'Checks the translation catalogues for mistakes that would break a page')]
final class TranslationsCheckCommand extends Command
{
    /**
     * Takes the project directory the catalogues are read from.
     */
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
        parent::__construct();
    }

    /**
     * Declares the optional locale argument and the `--complete` option.
     */
    protected function configure(): void
    {
        $this
            ->addArgument('locale', InputArgument::OPTIONAL, 'One locale, such as fr_FR (all of them when left out)')
            ->addOption('complete', null, InputOption::VALUE_NONE, 'Also require every string to be translated and none to be marked fuzzy');
    }

    /**
     * Checks the shipped catalogues, prints each problem, and fails when there is any or the locale is not valid.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale = $input->getArgument('locale');
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        if ($locale !== null && (!is_string($locale) || preg_match(LocaleNegotiator::PATTERN, $locale) !== 1)) {
            $errors->writeln('That is not a locale (try fr_FR).');

            return Command::FAILURE;
        }

        $problems = ShippedCatalogues::problems($this->projectDir, $locale, (bool) $input->getOption('complete'));
        foreach ($problems as $problem) {
            $output->writeln($problem, OutputInterface::OUTPUT_PLAIN);
        }
        if ($problems !== []) {
            $errors->writeln(count($problems) . ' problem' . (count($problems) === 1 ? '' : 's') . ' found.');

            return Command::FAILURE;
        }
        $output->writeln('No problems found.');

        return Command::SUCCESS;
    }
}
