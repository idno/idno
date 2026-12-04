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
 * An example of a console command: `example <text>` says the text back.
 */
#[AsCommand(name: 'example')]
final class ExampleCommand extends Command
{
    public function __construct(private readonly CommandTranslator $translator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->translator->register('example', dirname(__DIR__) . '/languages/');
        $this
            ->setDescription($this->translator->translate('Example plugin to show how to use the console plugin interface'))
            ->addArgument('echo', InputArgument::REQUIRED, $this->translator->translate('Text to echo'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln($this->translator->translate('You said... %s', [(string) $input->getArgument('echo')]));

        return Command::SUCCESS;
    }
}
