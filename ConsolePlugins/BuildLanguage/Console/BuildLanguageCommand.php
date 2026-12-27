<?php

declare(strict_types=1);

namespace ConsolePlugins\BuildLanguage\Console;

use Idno\Console\CommandTranslator;
use Idno\Core\PotGenerator;
use Idno\Translation\CatalogueDomain;
use Idno\Translation\CatalogueMerge;
use Idno\Translation\PoFile;
use Idno\Translation\ShippedCatalogues;
use Idno\Translation\SiteLanguages;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * `build-lang [core|all|plugin:Name|theme:Name]`: extracts the translatable strings of the code and templates into `.pot` files, in the
 * `languages/` folder of what they belong to, and brings the locale catalogues of the core and of the bundled plugins in step with their
 * template: a new string arrives empty, one the code no longer has goes, what translators wrote stays, and a language of `SiteLanguages::LOCALES`
 * that has no catalogue gets one. `composer console -- build-lang all` does everything; run it after adding or changing visible text.
 */
#[AsCommand(name: 'build-lang')]
final class BuildLanguageCommand extends Command
{
    /**
     * @param CommandTranslator $translator translates the command's description and argument help
     * @param string            $projectDir the project's root, where `Idno/`, `templates/`, `IdnoPlugins/` and `languages/` are
     */
    public function __construct(
        private readonly CommandTranslator $translator,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    )
    {
        parent::__construct();
    }

    /** Sets the command's description and its optional `target` argument (default `core`). */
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

    /**
     * Builds the target named by the `target` argument. An unknown target prints a usage line, and the command still exits with success.
     */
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

    /** Extracts the strings of the core code and templates into `languages/source/idno.pot`, then merges the language catalogues. */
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
        $this->writeIfChanged($potFile, $generator->generatePot('idno', is_file($potFile) ? (string) file_get_contents($potFile) : null));

        $count = count($generator->getStrings());
        $output->writeln("Core: extracted {$count} strings -> languages/source/idno.pot");
        $this->reportSkipped($generator, $output);
        $this->mergeCatalogues($basePath, 'idno', $output);
    }

    /**
     * Extracts the strings of one plugin (bundled or console plugin) into its `languages/<name>.pot` and merges the catalogues.
     * Prints an error and stops when no such plugin folder exists.
     */
    private function buildPlugin(
        string $basePath,
        string $name,
        OutputInterface $output
    ): void
    {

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
        $this->writeIfChanged($potFile, $generator->generatePot($domain, is_file($potFile) ? (string) file_get_contents($potFile) : null));

        $count = count($generator->getStrings());
        $relative = str_starts_with($pluginDir, $basePath)
            ? substr($pluginDir, strlen($basePath) + 1)
            : $pluginDir;
        $output->writeln("{$name}: extracted {$count} strings -> {$relative}/languages/{$domain}.pot");
        $this->reportSkipped($generator, $output);
        $this->mergeCatalogues($basePath, $domain, $output);
    }

    /** Extracts the strings of one theme into `Themes/<name>/languages/<name>.pot`. Prints an error and stops when no such theme folder exists. */
    private function buildTheme(
        string $basePath,
        string $name,
        OutputInterface $output
    ): void
    {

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
        $this->writeIfChanged($potFile, $generator->generatePot($domain, is_file($potFile) ? (string) file_get_contents($potFile) : null));

        $count = count($generator->getStrings());
        $output->writeln("{$name}: extracted {$count} strings -> Themes/{$name}/languages/{$domain}.pot");
    }

    /** Builds the core, then every plugin in `IdnoPlugins/` and `ConsolePlugins/`, then every theme. */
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

    /**
     * Merges a shipped domain's template into each of its locale catalogues, and creates the catalogue of every language of
     * `SiteLanguages::LOCALES` that has none. A domain that is not shipped (a console plugin, a theme) has no catalogues.
     */
    private function mergeCatalogues(string $basePath, string $domainName, OutputInterface $output): void
    {
        $domain = null;
        foreach (ShippedCatalogues::domains($basePath) as $shipped) {
            if ($shipped->domain === $domainName && str_starts_with($shipped->template, rtrim($basePath, '/') . '/')) {
                $domain = $shipped;
            }
        }
        if (!$domain instanceof CatalogueDomain || !is_file($domain->template)) {
            return;
        }
        $template = PoFile::parse((string) file_get_contents($domain->template));
        $locales = array_values(array_unique(array_merge($domain->locales(), array_keys(SiteLanguages::LOCALES))));
        sort($locales, SORT_STRING);
        $merge = new CatalogueMerge();
        $written = 0;
        foreach ($locales as $locale) {
            $file = $domain->catalogue($locale);
            $existing = is_file($file) ? PoFile::parse((string) file_get_contents($file)) : null;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0755, true);
            }
            $lost = $merge->dropped($template, $existing);
            if ($lost !== []) {
                $output->writeln("  {$domainName} {$locale}: dropped " . count($lost) . ' translated string' . (count($lost) === 1 ? '' : 's') . ' the code no longer has (carry a translation over by hand if the English only changed a little):');
                foreach ($lost as $msgid) {
                    $output->writeln('    ' . json_encode($msgid, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_PLAIN);
                }
            }
            $written += $this->writeIfChanged($file, $merge->merge($template, $existing, $locale)->render()) ? 1 : 0;
        }
        if ($written > 0) {
            $output->writeln("  {$domainName}: updated {$written} catalogue" . ($written === 1 ? '' : 's'));
        }
    }

    /** Says which calls could not be extracted because their argument is not one string literal, so an author can see them. */
    private function reportSkipped(PotGenerator $generator, OutputInterface $output): void
    {
        foreach ($generator->getSkipped() as $call) {
            $output->writeln("  not extracted (the argument is not one string literal): {$call['file']}:{$call['line']}");
        }
    }

    /** Writes the file unless it already holds exactly this; whether it was written. */
    private function writeIfChanged(string $file, string $content): bool
    {
        if (is_file($file) && file_get_contents($file) === $content) {
            return false;
        }
        file_put_contents($file, $content);

        return true;
    }
}
