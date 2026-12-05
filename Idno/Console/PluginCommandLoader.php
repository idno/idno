<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Kernel\PluginGate;
use Psr\Container\ContainerInterface;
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
     * @param list<array{name: string, plugin: string, id: string, description: string, aliases: list<string>, hidden: bool}> $map the commands, in the order of their plugins' names: name, plugin, service id, description, aliases and whether hidden
     */
    public function __construct(
        private readonly ContainerInterface $commands,
        private readonly array $map,
        private readonly PluginGate $gate,
    )
    {
    }

    /**
     * @return list<LazyCommand>
     */
    public function enabledCommands(): array
    {
        $enabled = [];
        $taken = [];
        foreach ($this->map as $command) {
            if (!$this->gate->isEnabled($command['plugin'])) {
                continue;
            }
            // Two plugins offering one name: the first of those that are on has it.
            $names = [$command['name'], ...$command['aliases']];
            if (array_intersect($names, $taken) !== []) {
                continue;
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
