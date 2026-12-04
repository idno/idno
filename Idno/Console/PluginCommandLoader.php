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
 * `idno.plugin_commands`. A command is built only when it is run or described; a command of a plugin that is off is not offered at all.
 */
final class PluginCommandLoader
{
    /**
     * @param array<string, array{plugin: string, id: string, description: string, aliases: list<string>, hidden: bool}> $map command name => its plugin, service id, description, aliases and whether it is hidden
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
        foreach ($this->map as $name => $command) {
            if (!$this->gate->isEnabled($command['plugin'])) {
                continue;
            }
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
