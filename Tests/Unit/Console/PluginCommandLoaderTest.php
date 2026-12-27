<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use Idno\Console\PluginCommandLoader;
use Idno\Kernel\PluginGate;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Which of the enabled plugins' commands the console offers, and what it says about those it leaves out.
 */
final class PluginCommandLoaderTest extends TestCase
{
    /** Catches: a plugin's command that is missing from the console because another plugin or the site has its name, with nothing in the log to say why. */
    public function testACommandSkippedBecauseItsNameIsTakenIsLoggedOnce(): void
    {
        $logger = $this->logger();
        $loader = $this->loader([
            $this->claim('Alpha', 'fixture:same', 'alpha.same'),
            $this->claim('Beta', 'fixture:same', 'beta.same'),
            $this->claim('Gamma', 'idno:upgrade', 'gamma.upgrade'),
        ], $logger);

        $offered = array_map(static fn ($command): string => (string) $command->getName(), $loader->enabledCommands(static fn (string $name): bool => $name === 'idno:upgrade'));

        $this->assertSame(['fixture:same'], $offered);
        $this->assertCount(2, $logger->lines);
        $this->assertStringContainsString('Beta', $logger->lines[0]);
        $this->assertStringContainsString('Gamma', $logger->lines[1]);
    }

    /** Catches: two commands of one plugin with the same name, one of them silently never run. */
    public function testADuplicateNameInOnePluginIsLogged(): void
    {
        $logger = $this->logger();
        $loader = $this->loader([
            $this->claim('Alpha', 'fixture:twice', 'alpha.one'),
            $this->claim('Alpha', 'fixture:twice', 'alpha.two'),
        ], $logger);

        $this->assertCount(1, $loader->enabledCommands());
        $this->assertCount(1, $logger->lines);
    }

    /** Catches: a request or a plugin author's text with line breaks written into the log as it stands. */
    public function testTheLoggedNamesHaveNoControlCharacters(): void
    {
        $logger = $this->logger();
        $loader = $this->loader([
            $this->claim('Alpha', "fixture:x\n", 'alpha.x'),
            $this->claim('Beta', "fixture:x\n", 'beta.x'),
        ], $logger);

        $loader->enabledCommands();

        $this->assertCount(1, $logger->lines);
        $this->assertStringNotContainsString("\n", $logger->lines[0]);
    }

    /** Catches: a plugin that is switched off getting a log line for a name it never offers. */
    public function testADisabledPluginsClaimIsNotLogged(): void
    {
        $logger = $this->logger();
        $loader = $this->loader([
            $this->claim('Alpha', 'fixture:same', 'alpha.same'),
            $this->claim('Off', 'fixture:same', 'off.same'),
        ], $logger, ['Alpha']);

        $this->assertCount(1, $loader->enabledCommands());
        $this->assertSame([], $logger->lines);
    }

    /**
     * A plugin's claim on a command name, as the loader's map holds it.
     *
     * @return array{name: string, plugin: string, id: string, description: string, aliases: list<string>, hidden: bool} The claim, with no description or aliases, not hidden.
     */
    private function claim(string $plugin, string $name, string $id): array
    {
        return ['name' => $name, 'plugin' => $plugin, 'id' => $id, 'description' => '', 'aliases' => [], 'hidden' => false];
    }

    /**
     * The command loader over a map of claims, with a stand-in for the plugin switch.
     *
     * @param list<array{name: string, plugin: string, id: string, description: string, aliases: list<string>, hidden: bool}> $map The claims the loader knows.
     * @param list<string>|null $enabled The plugins that are on; null means all are.
     */
    private function loader(array $map, AbstractLogger $logger, ?array $enabled = null): PluginCommandLoader
    {
        $gate = new class ($enabled) implements PluginGate {
            /** @param list<string>|null $enabled */
            public function __construct(private readonly ?array $enabled)
            {
            }

            /** Whether the plugin is among those the test switched on, or all are on. */
            public function isEnabled(string $plugin): bool
            {
                return $this->enabled === null || in_array($plugin, $this->enabled, true);
            }
        };

        return new PluginCommandLoader(new ServiceLocator([]), $map, $gate, $logger);
    }

    /** A logger that keeps each message it is given in `lines`, whatever the level. */
    private function logger(): object
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            /**
             * Keeps the message.
             *
             * @param mixed $level The severity; not used.
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };
    }
}
