<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Leaves out a plugin whose services cannot be wired, with every plugin that needs it, so that the container still builds.
 *
 * Every service of a plugin carries the tag `idno.plugin` with the plugin's name (config/services.php). A plugin is broken when
 * config/services.php found it so (its code did not load: the parameter `idno.broken_plugins` names it already), or when one of its
 * services that would be used has an error the container recorded on it (an argument that cannot be autowired, a parent class that
 * does not exist). A service is used when it is public, carries a tag a later pass collects (a listener, a command, a controller), or
 * another service needs it; an unused one is removed by Symfony as any unused service is. Every service of a broken plugin is
 * removed, with the aliases to it; then, until nothing changes, every plugin whose services need a removed one is broken too
 * ("needs <X>, which could not be loaded"). A core service that needs a plugin's service fails the build, with a message naming the
 * plugin and how to remove it. The reasons go into the parameter `idno.broken_plugins` (plugin name => reason).
 *
 * It runs before Symfony collects listeners, commands and controllers (TYPE_BEFORE_REMOVING, priority 100; their passes are at 0),
 * so nothing refers to a removed service yet. Registered by Idno\Kernel::build(); not a service.
 */
final class PluginIsolationPass implements CompilerPassInterface
{
    public const PARAMETER = 'idno.broken_plugins';

    public const TAG = 'idno.plugin';

    /** The longest reason, in bytes: it is shown to the site's administrator and written to the log. */
    private const MAX_REASON = 300;

    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, string> $broken */
        $broken = $container->hasParameter(self::PARAMETER) ? (array) $container->getParameter(self::PARAMETER) : [];

        /** @var array<string, string> $owners service id => plugin name */
        $owners = [];
        foreach ($container->findTaggedServiceIds(self::TAG) as $id => $tags) {
            $owners[$id] = (string) ($tags[0]['name'] ?? '');
        }

        $needed = $this->neededIds($container);
        foreach ($owners as $id => $plugin) {
            if (isset($broken[$plugin])) {
                continue;
            }
            $definition = $container->getDefinition($id);
            if ($definition->hasErrors() && $this->isUsed($id, $definition, $needed)) {
                $errors = $definition->getErrors();
                $broken[$plugin] = $this->bounded('A service could not be set up: ' . (string) reset($errors));
            }
        }

        /** @var array<string, string> $removed removed id => plugin name */
        $removed = [];
        $toRemove = array_keys($broken);
        while ($toRemove !== []) {
            foreach ($owners as $id => $plugin) {
                if (in_array($plugin, $toRemove, true)) {
                    $container->removeDefinition($id);
                    $removed[$id] = $plugin;
                    unset($owners[$id]);
                }
            }
            $this->removeAliases($container, $removed);
            $this->forgetControllers($container, $removed);
            $this->removeGeneratedDependants($container, $removed);

            $toRemove = [];
            foreach ($owners as $id => $plugin) {
                if (isset($broken[$plugin])) {
                    continue;
                }
                $missing = $this->firstRemovedReference($container->getDefinition($id), $removed);
                if ($missing !== null) {
                    $broken[$plugin] = sprintf('Needs %s, which could not be loaded.', $removed[$missing]);
                    $toRemove[] = $plugin;
                }
            }
        }

        if ($removed !== []) {
            foreach ($container->getDefinitions() as $id => $definition) {
                $missing = $this->firstRemovedReference($definition, $removed);
                if ($missing !== null) {
                    throw new LogicException(sprintf(
                        'The service "%s" needs "%s" of the plugin %s, which could not be loaded (%s). Remove the plugin: delete or move its folder.',
                        $id,
                        $missing,
                        $removed[$missing],
                        $broken[$removed[$missing]] ?? ''
                    ));
                }
            }
        }

        ksort($broken);
        $container->setParameter(self::PARAMETER, $broken);
    }

    /**
     * Whether Symfony would keep the service, and so fail the build on its error: it is public, carries a tag that a later pass
     * collects, or another service needs it.
     *
     * @param array<string, true> $needed
     */
    private function isUsed(string $id, Definition $definition, array $needed): bool
    {
        if ($definition->isPublic() || isset($needed[$id])) {
            return true;
        }
        foreach (array_keys($definition->getTags()) as $tag) {
            if ($tag !== self::TAG && !str_starts_with($tag, 'container.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ids other services need (a reference that fails the build when its service is missing), with the services aliases point to.
     *
     * @return array<string, true>
     */
    private function neededIds(ContainerBuilder $container): array
    {
        $needed = [];
        foreach ($container->getDefinitions() as $id => $definition) {
            foreach ($this->references($definition) as $reference) {
                if ((string) $reference !== $id && $reference->getInvalidBehavior() === ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE) {
                    $needed[(string) $reference] = true;
                }
            }
        }
        foreach ($container->getAliases() as $alias) {
            $needed[(string) $alias] = true;
        }

        return $needed;
    }

    /**
     * Removes the aliases to removed services (and aliases to those), counting each as removed.
     *
     * @param array<string, string> $removed
     */
    private function removeAliases(ContainerBuilder $container, array &$removed): void
    {
        do {
            $changed = false;
            foreach ($container->getAliases() as $alias => $target) {
                if (isset($removed[(string) $target])) {
                    $container->removeAlias($alias);
                    $removed[$alias] = $removed[(string) $target];
                    $changed = true;
                }
            }
        } while ($changed);
    }

    /**
     * Removes the definitions Symfony generated for removed services (hidden ids, starting with a dot, such as the service locator
     * of a controller's arguments) that cannot do without one, until none is left.
     *
     * @param array<string, string> $removed
     */
    private function removeGeneratedDependants(ContainerBuilder $container, array &$removed): void
    {
        do {
            $changed = false;
            foreach ($container->getDefinitions() as $id => $definition) {
                if (!str_starts_with($id, '.')) {
                    continue;
                }
                $missing = $this->firstRemovedReference($definition, $removed);
                if ($missing !== null) {
                    $container->removeDefinition($id);
                    $removed[$id] = $removed[$missing];
                    $changed = true;
                }
            }
            $this->removeAliases($container, $removed);
        } while ($changed);
    }

    /**
     * The first removed id the definition cannot do without, or null.
     *
     * @param array<string, string> $removed
     */
    private function firstRemovedReference(Definition $definition, array $removed): ?string
    {
        foreach ($this->references($definition) as $reference) {
            if (isset($removed[(string) $reference]) && $reference->getInvalidBehavior() === ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE) {
                return (string) $reference;
            }
        }

        return null;
    }

    /**
     * Every reference a definition holds: in its arguments, properties, method calls, factory and configurator, and inside the
     * definitions and argument values (closures, iterators, locators) these hold.
     *
     * @return list<Reference>
     */
    private function references(mixed $value): array
    {
        if ($value instanceof Reference) {
            return [$value];
        }
        if ($value instanceof Definition) {
            $parts = [$value->getArguments(), $value->getProperties(), $value->getFactory(), $value->getConfigurator()];
            foreach ($value->getMethodCalls() as $call) {
                $parts[] = $call[1] ?? [];
            }

            return $this->references($parts);
        }
        if ($value instanceof ArgumentInterface) {
            return $this->references($value->getValues());
        }
        if (is_array($value)) {
            $found = [];
            foreach ($value as $item) {
                array_push($found, ...$this->references($item));
            }

            return $found;
        }

        return [];
    }

    /**
     * Takes removed controllers out of the map of controller arguments, which a later pass reads by looking each controller up.
     *
     * @param array<string, string> $removed
     */
    private function forgetControllers(ContainerBuilder $container, array $removed): void
    {
        // An alias to the locator Symfony generated.
        if (!$container->has('argument_resolver.controller_locator')) {
            return;
        }
        $locator = $container->findDefinition('argument_resolver.controller_locator');
        $controllers = $locator->getArgument(0);
        if (!is_array($controllers)) {
            return;
        }
        foreach (array_keys($controllers) as $controller) {
            if (isset($removed[explode('::', (string) $controller)[0]])) {
                unset($controllers[$controller]);
            }
        }
        $locator->replaceArgument(0, $controllers);
    }

    private function bounded(string $reason): string
    {
        $reason = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $reason);

        return strlen($reason) > self::MAX_REASON ? mb_strcut($reason, 0, self::MAX_REASON - 3, 'UTF-8') . '...' : $reason;
    }
}
