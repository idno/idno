<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Idno\Console\PluginCommandLoader;
use Idno\Kernel\PluginGate;
use Symfony\Component\Console\DependencyInjection\AddConsoleCommandPass;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Keeps a plugin's console commands out of Symfony's command loader, so that they are offered only while the plugin is on.
 *
 * A plugin's command (`#[AsCommand]` on a class under its `Console/`, or its `Http/` or `Service/`: the services tagged `idno.plugin`) is
 * prepared by Symfony's own `AddConsoleCommandPass`, run on a copy of that one service so that nothing else is affected, and the result is
 * kept apart: the parameter `idno.plugin_commands` (`name => plugin, service id, description, aliases, hidden`) and a locator that builds
 * the commands. `Idno\Console\PluginCommandLoader` (a public service registered here) gives `Idno\Console\Application` a lazy command for
 * each entry whose plugin `PluginGate::isEnabled()` says is on. The `console.command` tag is taken off the plugin's service.
 *
 * A plugin class that is marked as a command but cannot be one (it does not extend `Command` and cannot be invoked, a name or an alias is
 * malformed or missing, a name is already another plugin's) is recorded as an error of its service by recordErrors(), which
 * `PluginIsolationPass` asks first: the plugin is left out, as for any other service that cannot be wired, and Symfony's pass never sees it.
 * The names of core's commands are not defended here: `Application` offers a plugin's command only under a name nothing else has.
 *
 * Runs at `TYPE_BEFORE_REMOVING`, priority 50: after the isolation pass (100) and before `AddConsoleCommandPass` (0). Registered by
 * Idno\Kernel::build(); not a service.
 */
final class PluginCommandPass implements CompilerPassInterface
{
    public const PARAMETER = 'idno.plugin_commands';

    private const TAG = 'console.command';

    /** What Symfony's `Command::setName()` accepts, and no percent sign (a parameter's key is not read for placeholders). */
    private const NAME = '/^[^\:%]++(\:[^\:%]++)*$/';

    /**
     * Records on each plugin service whose command cannot be registered why (`Definition::addError()`), so that `PluginIsolationPass` leaves
     * the plugin out. Called by that pass, before it looks for errors.
     */
    public static function recordErrors(ContainerBuilder $container): void
    {
        /** @var array<string, array<string, array{plugin: string, id: string, description: string, aliases: list<string>, hidden: bool}>> $found service id => its commands */
        $found = [];
        /** @var array<string, true> $failed the plugins with a service that cannot be a command: they claim no name */
        $failed = [];
        $services = self::services($container);
        foreach ($services as $id => $plugin) {
            try {
                $found[$id] = self::collect($container, $id, $plugin)['commands'];
            } catch (\InvalidArgumentException $e) {
                $container->getDefinition($id)->addError($e->getMessage());
                $failed[$plugin] = true;
            }
        }

        // The first plugin (in the order of the names) to claim a name has it; a later one that claims it too cannot be loaded.
        $taken = [];
        foreach ($found as $id => $commands) {
            $plugin = $services[$id];
            if (isset($failed[$plugin])) {
                continue;
            }
            foreach ($commands as $name => $command) {
                foreach ([$name, ...$command['aliases']] as $each) {
                    if (isset($taken[$each]) && $taken[$each] !== $plugin) {
                        $container->getDefinition($id)->addError(sprintf('The command "%s" is already provided by the plugin %s.', $each, $taken[$each]));
                        $failed[$plugin] = true;
                        continue 3;
                    }
                }
            }
            foreach ($commands as $name => $command) {
                foreach ([$name, ...$command['aliases']] as $each) {
                    $taken[$each] = $plugin;
                }
            }
        }
    }

    public function process(ContainerBuilder $container): void
    {
        $map = [];
        $references = [];
        foreach (self::services($container) as $id => $plugin) {
            $collected = self::collect($container, $id, $plugin);
            foreach ($collected['definitions'] as $definitionId => $definition) {
                $container->setDefinition($definitionId, $definition);
            }
            $container->getDefinition($id)->clearTag(self::TAG);
            foreach ($collected['commands'] as $name => $command) {
                $map[$name] = $command;
                $references[$command['id']] = new Reference($command['id']);
            }
        }
        $container->setParameter(self::PARAMETER, $map);

        // The gate's own id: Symfony has already resolved the references to aliases, and removes a private alias next.
        $gate = PluginGate::class;
        while ($container->hasAlias($gate)) {
            $gate = (string) $container->getAlias($gate);
        }
        $container->register(PluginCommandLoader::class, PluginCommandLoader::class)
            ->setPublic(true)
            ->setArguments([ServiceLocatorTagPass::register($container, $references), '%' . self::PARAMETER . '%', new Reference($gate)]);
    }

    /**
     * The plugin services that carry the tag, in the order of their plugins' names, so that the first of two plugins to claim a name does not depend on the file system.
     *
     * @return array<string, string> service id => plugin name
     */
    private static function services(ContainerBuilder $container): array
    {
        $plugins = [];
        foreach ($container->findTaggedServiceIds(PluginIsolationPass::TAG) as $id => $tags) {
            if ($container->getDefinition($id)->hasTag(self::TAG)) {
                $plugins[$id] = (string) ($tags[0]['name'] ?? '');
            }
        }
        uksort($plugins, static fn (string $a, string $b): int => [$plugins[$a], $a] <=> [$plugins[$b], $b]);

        return $plugins;
    }

    /**
     * What Symfony's pass makes of one plugin service: the commands it stands for, and the definitions that serve them (the service itself, with the
     * calls that name the command, and for an invokable class the command that calls it).
     *
     * @return array{commands: array<string, array{plugin: string, id: string, description: string, aliases: list<string>, hidden: bool}>, definitions: array<string, Definition>}
     *
     * @throws \InvalidArgumentException when the service cannot be a command, saying why
     */
    private static function collect(ContainerBuilder $container, string $id, string $plugin): array
    {
        $scratch = new ContainerBuilder();
        $scratch->setDefinition($id, clone $container->getDefinition($id));
        try {
            (new AddConsoleCommandPass())->process($scratch);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException($e->getMessage(), 0, $e);
        }
        if ($scratch->getParameter('console.command.ids') !== []) {
            throw new \InvalidArgumentException(sprintf('The command class %s has no name: give #[AsCommand] one.', (string) $container->getDefinition($id)->getClass()));
        }

        /** @var array<string, string> $names command name or alias => the id of the service that is the command */
        $names = $scratch->getDefinition('console.command_loader')->getArgument(1);
        $commands = [];
        foreach ($names as $name => $commandId) {
            if (preg_match(self::NAME, (string) $name) !== 1) {
                throw new \InvalidArgumentException(sprintf('The command name "%s" is not valid.', $name));
            }
            if (!isset($commands[$commandId])) {
                $commands[$commandId] = ['name' => (string) $name, 'aliases' => []];
            } else {
                $commands[$commandId]['aliases'][] = (string) $name;
            }
        }

        $definitions = [];
        foreach ($scratch->getDefinitions() as $definitionId => $definition) {
            if ($definitionId === 'console.command_loader' || str_starts_with($definitionId, '.service_locator.') || $definition->getClass() === \Symfony\Component\Console\Command\LazyCommand::class) {
                continue;
            }
            $definitions[$definitionId] = $definition;
        }

        $found = [];
        foreach ($commands as $commandId => $command) {
            $description = '';
            $hidden = false;
            foreach ($definitions[$commandId]->getMethodCalls() as [$method, $arguments]) {
                if ($method === 'setDescription') {
                    // Symfony escapes it (`%%`) for the call that sets it; a parameter set by a pass is stored as it is.
                    $description = str_replace('%%', '%', (string) $arguments[0]);
                } elseif ($method === 'setHidden') {
                    $hidden = (bool) $arguments[0];
                }
            }
            $found[$command['name']] = ['plugin' => $plugin, 'id' => $commandId, 'description' => $description, 'aliases' => $command['aliases'], 'hidden' => $hidden];
        }

        return ['commands' => $found, 'definitions' => $definitions];
    }
}
