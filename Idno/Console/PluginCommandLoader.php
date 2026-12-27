<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Http\Page\LogText;
use Idno\Kernel\PluginGate;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\LazyCommand;

/**
 * The commands of the installed plugins that are on, for Idno\Console\Application to offer.
 *
 * Idno\Kernel\Compiler\PluginCommandPass registers it (public) with a locator of the command services and the parameter
 * `idno.plugin_commands`. A plugin that is off claims no name. A command is built only when it is run or described; a command of a plugin that is off is not offered at all.
 */
final class PluginCommandLoader
{
    /**
     * Keeps the command map, the locator that builds each command, the plugin gate and the logger.
     *
     * @param list<array{name: string, plugin: string, id: string, description: string, aliases: list<string>, hidden: bool}> $map the commands, in the order of their plugins' names: name, plugin, service id, description, aliases and whether hidden
     */
    public function __construct(
        private readonly ContainerInterface $commands,
        private readonly array $map,
        private readonly PluginGate $gate,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * The commands to offer: one lazy command for each command of a plugin that is on, in the order of the map. A command whose name
     * or alias is already taken (by an earlier plugin, or, when `$isTaken` says so, by the application) is left out and a warning is
     * logged. Nothing is built here: each command's service is fetched only when it is run or described.
     *
     * @param (callable(string): bool)|null $isTaken whether the application already has a command of that name (core's), which a plugin's never replaces
     *
     * @return list<LazyCommand> the commands to register, in the order of the map; empty when no plugin command is on
     */
    public function enabledCommands(?callable $isTaken = null): array
    {
        $enabled = [];
        $taken = [];
        $owners = [];
        foreach ($this->map as $command) {
            if (!$this->gate->isEnabled($command['plugin'])) {
                continue;
            }
            // Two plugins offering one name (or one plugin offering it twice): the first of those that are on has it. The site's own commands keep theirs.
            $names = [$command['name'], ...$command['aliases']];
            $clash = array_values(array_intersect($names, $taken))[0] ?? null;
            if ($clash === null && $isTaken !== null) {
                foreach ($names as $name) {
                    if ($isTaken((string) $name)) {
                        $clash = $name;
                        break;
                    }
                }
            }
            if ($clash !== null) {
                // Said once for each command left out; the names are a plugin author's text.
                $this->logger->warning(sprintf(
                    'The command "%s" of the plugin %s is not offered: the name is already taken by %s.',
                    LogText::clean((string) $clash, 100),
                    LogText::clean($command['plugin'], 100),
                    isset($owners[$clash]) ? 'a command of the plugin ' . LogText::clean($owners[$clash], 100) : 'a command of the site'
                ));
                continue;
            }
            foreach ($names as $name) {
                $owners[$name] = $command['plugin'];
            }
            array_push($taken, ...$names);
            $name = $command['name'];
            $id = $command['id'];
            $enabled[] = new LazyCommand(
                (string) $name,
                $command['aliases'],
                $command['description'],
                $command['hidden'],
                function () use ($id): Command {
                    $command = $this->commands->get($id);
                    \assert($command instanceof Command);

                    return $command;
                },
            );
        }

        return $enabled;
    }
}
