<?php

declare(strict_types=1);

namespace ConsolePlugins\Example\Console;

use Idno\Console\CommandTranslator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * An example of a console command: `example <text>` says the text back, for example `composer console -- example hello` prints
 * `You said... hello`. Copy it as a starting point for a console plugin: the command's name comes from `#[AsCommand]`, its description and
 * argument from `configure()`, its work from `execute()`, and every text a person reads goes through the translator.
 */
#[AsCommand(name: 'example')]
final class ExampleCommand extends Command
{
    /**
     * @param CommandTranslator $translator translates the command's texts; `configure()` points it at this plugin's `languages/` folder
     */
    public function __construct(private readonly CommandTranslator $translator)
    {
        parent::__construct();
    }

    /**
     * Gives the command its description and its `echo` argument, and registers this plugin's translations.
     */
    protected function configure(): void
    {
        $this->translator->register('example', dirname(__DIR__) . '/languages/');
        $this
            ->setDescription($this->translator->translate('Example plugin to show how to use the console plugin interface'))
            ->addArgument('echo', InputArgument::REQUIRED, $this->translator->translate('Text to echo'));
    }

    /**
     * Prints the `echo` argument back, prefixed with the translated "You said..." text.
     *
     * @return int Command::SUCCESS
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln($this->translator->translate('You said... %s', [(string) $input->getArgument('echo')]));

        return Command::SUCCESS;
    }
}
