<?php

declare(strict_types=1);

namespace ConsolePlugins\BuildLanguage\Console;

use Idno\Console\CommandTranslator;
use Idno\Core\PotGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * `build-lang [core|all|plugin:Name|theme:Name]`: extracts the translatable strings of the code and templates into `.pot` files, in the
 * `languages/` folder of what they belong to.
 */
#[AsCommand(name: 'build-lang')]
final class BuildLanguageCommand extends Command
{
    public function __construct(
        private readonly CommandTranslator $translator,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription($this->translator->translate('Extract translatable strings from PHP files and generate .pot files'))
            ->addArgument(
                'target',
                InputArgument::OPTIONAL,
                $this->translator->translate('Target: "core", "plugin:Name", "theme:Name", or "all"'),
                'core'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $target = (string) $input->getArgument('target');
        $basePath = $this->projectDir;

        if ($target === 'all') {
            $this->buildAll($basePath, $output);
        } elseif ($target === 'core') {
            $this->buildCore($basePath, $output);
        } elseif (str_starts_with($target, 'plugin:')) {
            $this->buildPlugin($basePath, substr($target, 7), $output);
        } elseif (str_starts_with($target, 'theme:')) {
            $this->buildTheme($basePath, substr($target, 6), $output);
        } else {
            $output->writeln("<error>Unknown target: {$target}</error>");
            $output->writeln('Usage: build-lang [core|all|plugin:Name|theme:Name]');
        }

        return Command::SUCCESS;
    }

    private function buildCore(string $basePath, OutputInterface $output): void
    {
        $generator = new PotGenerator();

        $dirs = [
            $basePath . '/Idno',
            $basePath . '/templates',
        ];

        foreach ($dirs as $dir) {
            if (is_dir($dir)) {
                $generator->extractFromDirectory($dir, $basePath);
            }
        }

        // Also extract from the console entry point
        $consoleFile = $basePath . '/idno.php';
        if (file_exists($consoleFile)) {
            $generator->extractFromFile($consoleFile, $basePath);
        }

        $outputDir = $basePath . '/languages/source';
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $potFile = $outputDir . '/idno.pot';
        $content = $generator->generatePot('idno');
        file_put_contents($potFile, $content);

        $count = count($generator->getStrings());
        $output->writeln("Core: extracted {$count} strings -> languages/source/idno.pot");
    }

    private function buildPlugin(
        string $basePath,
        string $name,
        OutputInterface $output
    ): void {

        $pluginDir = $basePath . '/IdnoPlugins/' . $name;
        if (!is_dir($pluginDir)) {
            // Try ConsolePlugins
            $pluginDir = $basePath . '/ConsolePlugins/' . $name;
            if (!is_dir($pluginDir)) {
                $output->writeln("<error>Plugin directory not found: {$name}</error>");
                return;
            }
        }

        $domain = strtolower($name);
        $generator = new PotGenerator();
        $generator->extractFromDirectory($pluginDir, $pluginDir);

        $outputDir = $pluginDir . '/languages';
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $potFile = $outputDir . '/' . $domain . '.pot';
        $content = $generator->generatePot($domain);
        file_put_contents($potFile, $content);

        $count = count($generator->getStrings());
        $relative = str_starts_with($pluginDir, $basePath)
            ? substr($pluginDir, strlen($basePath) + 1)
            : $pluginDir;
        $output->writeln("{$name}: extracted {$count} strings -> {$relative}/languages/{$domain}.pot");
    }

    private function buildTheme(
        string $basePath,
        string $name,
        OutputInterface $output
    ): void {

        $themeDir = $basePath . '/Themes/' . $name;
        if (!is_dir($themeDir)) {
            $output->writeln("<error>Theme directory not found: {$name}</error>");
            return;
        }

        $domain = strtolower($name);
        $generator = new PotGenerator();
        $generator->extractFromDirectory($themeDir, $themeDir);

        $outputDir = $themeDir . '/languages';
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $potFile = $outputDir . '/' . $domain . '.pot';
        $content = $generator->generatePot($domain);
        file_put_contents($potFile, $content);

        $count = count($generator->getStrings());
        $output->writeln("{$name}: extracted {$count} strings -> Themes/{$name}/languages/{$domain}.pot");
    }

    private function buildAll(string $basePath, OutputInterface $output): void
    {
        $output->writeln('Building all language files...');
        $output->writeln('');

        // Core
        $this->buildCore($basePath, $output);

        // IdnoPlugins
        $pluginDir = $basePath . '/IdnoPlugins';
        if (is_dir($pluginDir)) {
            foreach (new \DirectoryIterator($pluginDir) as $item) {
                if ($item->isDot() || !$item->isDir()) {
                    continue;
                }
                $this->buildPlugin($basePath, $item->getFilename(), $output);
            }
        }

        // ConsolePlugins
        $consoleDir = $basePath . '/ConsolePlugins';
        if (is_dir($consoleDir)) {
            foreach (new \DirectoryIterator($consoleDir) as $item) {
                if ($item->isDot() || !$item->isDir()) {
                    continue;
                }
                $this->buildPlugin($basePath, $item->getFilename(), $output);
            }
        }

        // Themes
        $themeDir = $basePath . '/Themes';
        if (is_dir($themeDir)) {
            foreach (new \DirectoryIterator($themeDir) as $item) {
                if ($item->isDot() || !$item->isDir()) {
                    continue;
                }
                $this->buildTheme($basePath, $item->getFilename(), $output);
            }
        }

        $output->writeln('');
        $output->writeln('Done.');
    }
}
