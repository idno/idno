<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\ExternalPlugins;
use Tests\Support\PrivateSiteTestCase;

/**
 * A plugin's console commands (`#[AsCommand]` classes under its `Console/`) are offered and run only while the plugin is enabled, and the
 * legacy console plugin scan loads and builds nothing it should not.
 */
final class PluginCommandsTest extends PrivateSiteTestCase
{
    use ExternalPlugins;

    private const HELLO = 'FixtureHello';

    /**
     * Has the site look for plugins in a temporary folder of this test.
     *
     * @return array<string, string> Environment variables for the site, by name.
     */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_EXTERNAL_PLUGIN_PATH' => $this->externalPluginPath()];
    }

    /**
     * Starts the site and adds an administrator.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->addUser('owner', admin: true);
    }

    /**
     * Deletes the temporary plugins.
     */
    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->removeExternalPlugins();
        }
    }

    /**
     * A command that extends `Command`, and one that is invokable.
     *
     * @param string $plugin The plugin's name, used in its namespace.
     * @param string $name The name of the command that extends `Command`.
     * @param string $invoked The name of the invokable command.
     * @return array<string, string> The file contents by path inside the plugin's folder.
     */
    private static function helloFiles(string $plugin = self::HELLO, string $name = 'fixture:hello', string $invoked = 'fixture:invoked'): array
    {
        return [
            'Console/HelloCommand.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\\{$plugin}\\Console;

                use Symfony\\Component\\Console\\Attribute\\AsCommand;
                use Symfony\\Component\\Console\\Command\\Command;
                use Symfony\\Component\\Console\\Input\\InputInterface;
                use Symfony\\Component\\Console\\Output\\OutputInterface;

                #[AsCommand(name: '{$name}', description: 'Says hello from a fixture plugin (100%fixture%)')]
                final class HelloCommand extends Command
                {
                    protected function execute(InputInterface \$input, OutputInterface \$output): int
                    {
                        \$output->writeln('hello from the fixture');

                        return Command::SUCCESS;
                    }
                }
                PHP,
            'Console/InvokedCommand.php' => <<<PHP
                <?php

                declare(strict_types=1);

                namespace IdnoPlugins\\{$plugin}\\Console;

                use Symfony\\Component\\Console\\Attribute\\AsCommand;
                use Symfony\\Component\\Console\\Command\\Command;
                use Symfony\\Component\\Console\\Output\\OutputInterface;

                #[AsCommand(name: '{$invoked}', description: 'Is invoked, and not a Command')]
                final class InvokedCommand
                {
                    public function __invoke(OutputInterface \$output): int
                    {
                        \$output->writeln('invoked from the fixture');

                        return Command::SUCCESS;
                    }
                }
                PHP,
        ];
    }

    /**
     * Turns a plugin on in the site.
     */
    private function enable(string $plugin): void
    {
        $this->assertTrue($this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable(' . $this->literal($plugin) . ');'));
    }

    /** The command names `list` offers. @return list<string> */
    private function listed(): array
    {
        [$exit, $stdout, $stderr] = $this->console('list', '--raw');
        $this->assertSame(0, $exit, $stdout . $stderr);

        return array_map(static fn (string $line): string => (string) strtok($line, ' '), array_filter(explode("\n", $stdout)));
    }

    /**
     * Catches: a plugin the administrator switched off still offering, and letting people run, its commands; and an enabled plugin's command (one that
     * extends Command, one that is only invokable) missing from the console or failing to run.
     */
    public function testAPluginsCommandsAreOfferedAndRunOnlyWhileItIsEnabled(): void
    {
        $this->writePlugin(self::HELLO, self::helloFiles());

        $this->assertNotContains('fixture:hello', $this->listed());
        $this->assertNotContains('fixture:invoked', $this->listed());
        [$exit] = $this->console('fixture:hello');
        $this->assertSame(1, $exit, 'a switched-off plugin\'s command answers as one that does not exist');

        $this->enable(self::HELLO);

        $this->assertContains('fixture:hello', $this->listed());
        [$exit, $stdout, $stderr] = $this->console('fixture:hello');
        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('hello from the fixture', $stdout);

        [$exit, $stdout, $stderr] = $this->console('fixture:invoked');
        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('invoked from the fixture', $stdout);

        [, $stdout] = $this->console('list', '--raw');
        $this->assertStringContainsString('Says hello from a fixture plugin (100%fixture%)', $stdout, 'the description is listed, a percent sign as written');
    }

    /** Catches: a plugin's command taking the place of a core command (the upgrade) for as long as the plugin is on. */
    public function testAPluginCannotReplaceACoreCommand(): void
    {
        $this->writePlugin(self::HELLO, self::helloFiles(name: 'idno:upgrade'));
        $this->enable(self::HELLO);

        [$exit, $stdout, $stderr] = $this->console('idno:upgrade', '--status');

        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('Schema status', $stdout);
        $this->assertStringNotContainsString('hello from the fixture', $stdout);
    }

    /**
     * Catches: a plugin class marked as a command that is not one, or with a malformed name, failing the build of the console and of the
     * site for everybody instead of leaving that plugin out.
     */
    public function testAPluginWithAClassThatIsNotACommandIsLeftOutAndTheSiteKeepsServing(): void
    {
        $this->writePlugin('FixtureNotACommand', ['Console/Thing.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureNotACommand\Console;

            #[\Symfony\Component\Console\Attribute\AsCommand(name: 'fixture:thing')]
            final class Thing
            {
            }
            PHP]);
        $this->writePlugin('FixtureBadName', self::helloFiles('FixtureBadName', 'fixture::two-colons', 'fixture:bad-invoked'));
        $this->writePlugin(self::HELLO, self::helloFiles());
        $this->enable(self::HELLO);

        $this->assertSame(200, $this->site()->request('GET', '')->status);
        $this->assertSame(['FixtureBadName', 'FixtureNotACommand'], array_keys($this->siteParameter('idno.broken_plugins')));
        $this->assertContains('fixture:hello', $this->listed(), 'a healthy plugin keeps its commands');
    }

    /**
     * Catches: an enabled plugin losing everything it has (routes, listeners, commands) because a plugin that is switched off offers the
     * same command name, or two enabled plugins running whichever command their folders happen to list first.
     */
    public function testAnEnabledPluginsCommandWinsOverADisabledPluginsOfTheSameName(): void
    {
        $this->writePlugin('FixtureAlpha', self::helloFiles('FixtureAlpha', 'fixture:same', 'fixture:alpha-invoked'));
        $this->writePlugin('FixtureBeta', self::helloFiles('FixtureBeta', 'fixture:same', 'fixture:beta-invoked'));
        $this->enable('FixtureBeta');

        $this->assertSame([], $this->siteParameter('idno.broken_plugins'));
        [$exit, $stdout, $stderr] = $this->console('fixture:same');
        $this->assertSame(0, $exit, $stdout . $stderr);
        $this->assertStringContainsString('hello from the fixture', $stdout);
        $this->assertContains('fixture:beta-invoked', $this->listed());
        $this->assertNotContains('fixture:alpha-invoked', $this->listed());

        $this->enable('FixtureAlpha');

        $this->assertSame([], $this->siteParameter('idno.broken_plugins'), 'neither plugin is broken');
        $this->assertContains('fixture:alpha-invoked', $this->listed());
        $this->assertContains('fixture:beta-invoked', $this->listed());
    }

    /**
     * Catches: a class with a syntax error in a third-party ConsolePlugins folder failing the build of the container, so that every page
     * of the site answers with an error.
     */
    public function testABrokenClassInAThirdPartyConsolePluginFolderLeavesTheSiteServing(): void
    {
        $folder = dirname(__DIR__, 2) . '/ConsolePlugins/FixtureBrokenConsole';
        mkdir($folder . '/Console', 0777, true);
        file_put_contents($folder . '/Console/Broken.php', "<?php\nnamespace ConsolePlugins\\FixtureBrokenConsole\\Console;\nfinal class Broken { public function x( }\n");
        try {
            $this->assertSame(200, $this->site()->request('GET', '')->status);
            $this->listed();
        } finally {
            unlink($folder . '/Console/Broken.php');
            rmdir($folder . '/Console');
            rmdir($folder);
        }
    }

    /**
     * Catches: a plugin that is switched off still having its old-style console class (`ConsoleMain.php`) loaded, and so run, every time
     * the console starts.
     */
    public function testADisabledPluginsLegacyConsoleClassIsNotLoaded(): void
    {
        $this->writePlugin('FixtureLegacy', ['ConsoleMain.php' => <<<'PHP'
            <?php

            namespace IdnoPlugins\FixtureLegacy {
                file_put_contents(__DIR__ . '/loaded', "loaded\n", FILE_APPEND);

                class ConsoleMain extends \Idno\Common\ConsolePlugin
                {
                    public function getCommand()
                    {
                        return 'fixture:legacy';
                    }

                    public function getDescription()
                    {
                        return 'An old-style console plugin';
                    }

                    public function getParameters()
                    {
                        return [];
                    }

                    public function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output)
                    {
                        $output->writeln('legacy ran');
                    }
                }
            }
            PHP]);
        $marker = $this->externalPluginPath() . '/IdnoPlugins/FixtureLegacy/loaded';

        $this->assertNotContains('fixture:legacy', $this->listed());
        $this->assertFileDoesNotExist($marker);

        $this->enable('FixtureLegacy');

        $this->assertContains('fixture:legacy', $this->listed());
        [$exit, $stdout] = $this->console('fixture:legacy');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('legacy ran', $stdout);
    }

    /**
     * Catches: the scan for old-style console plugins running the constructor of any class found under a plugin's `Console/` folder (a helper
     * that does work when it is built).
     */
    public function testAClassThatIsNotAConsolePluginIsNotInstantiated(): void
    {
        $this->writePlugin('FixtureHelper', ['Console/Helper.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace IdnoPlugins\FixtureHelper\Console;

            final class Helper
            {
                public function __construct()
                {
                    file_put_contents(__DIR__ . '/instantiated', "built\n", FILE_APPEND);
                }
            }
            PHP]);
        $this->enable('FixtureHelper');

        $this->listed();

        $this->assertFileDoesNotExist($this->externalPluginPath() . '/IdnoPlugins/FixtureHelper/Console/instantiated');
    }
}
