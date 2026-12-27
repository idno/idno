<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Idno\Http\Page\LogText;
use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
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
 * config/services.php found it so (its code did not load: the parameter `idno.broken_plugins` names it already), PluginContributionsPass
 * did (it decorates a core service or carries a tag the plugin's on-switch does not cover), or when one of its
 * services that would be used has an error the container recorded on it (an argument that cannot be autowired, a parent class that
 * does not exist, a listener Symfony could not register: PluginListenerPass::recordErrors(), a command that cannot be one: PluginCommandPass::recordErrors()) or needs a service id the container does
 * not have. A service is used when it is public, carries a tag a later pass collects (a listener, a command, a controller), or another
 * service needs it; an unused one is removed by Symfony as any unused service is. Every service of a broken plugin is removed, with the aliases to it; then, until nothing changes, every plugin whose
 * services need a removed one is broken too ("Needs <X>, which could not be loaded.").
 *
 * Some of Symfony's collectors (Twig extensions, argument value resolvers, Messenger handlers, ...) run before this pass and have put
 * a removed service into a core service already: a method call that passes it (`addExtension()`) is dropped, and it is taken out of
 * the lists and locators that hold it (a call that passes such a list keeps the rest); a definition Symfony generated around it (a
 * hidden id, starting with a dot) is removed with it. No plugin's service decorates another by now: PluginContributionsPass has left
 * out the plugins that would, before Symfony applied any decoration.
 * Only a core service that takes a plugin's service directly (a constructor argument, a property, a factory) fails the build, with a
 * message naming the plugin and how to remove it. The passes that collect listeners, commands and controllers run after this one
 * (TYPE_BEFORE_REMOVING, priority 100; theirs are at 0) and never see a removed service. The reasons go into the parameter
 * `idno.broken_plugins` (plugin name => reason). Registered by Idno\Kernel::build(); not a service.
 */
final class PluginIsolationPass implements CompilerPassInterface
{
    /** The container parameter that maps a plugin's name to why it was left out. */
    public const PARAMETER = 'idno.broken_plugins';

    /** The tag every plugin service carries, with the plugin's name as its `name` attribute. */
    public const TAG = 'idno.plugin';

    /** The longest reason, in bytes: it is shown to the site's administrator and written to the log. */
    private const MAX_REASON = 300;

    private readonly \stdClass $gone;

    /**
     * Takes no arguments: the pass reads everything from the container it is given.
     */
    public function __construct()
    {
        $this->gone = new \stdClass();
    }

    /**
     * Finds the plugins whose services cannot be wired, removes every service of each (and of each plugin that needs one
     * of them), and records the reasons in `idno.broken_plugins`.
     *
     * @param ContainerBuilder $container The container being compiled; it is changed in place
     */
    public function process(ContainerBuilder $container): void
    {
        // A listener Symfony could not register is an error of its service, as an argument that cannot be autowired is.
        PluginListenerPass::recordErrors($container);
        // So is a command that cannot be one (not a command class, a name that is not valid or already taken).
        PluginCommandPass::recordErrors($container);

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
            if (!$this->isUsed($id, $definition, $needed)) {
                continue;
            }
            if ($definition->hasErrors()) {
                $errors = $definition->getErrors();
                $broken[$plugin] = self::boundedReason('A service could not be set up: ' . (string) reset($errors));
                continue;
            }
            $unknown = $this->firstUnknownReference($container, $definition);
            if ($unknown !== null) {
                $broken[$plugin] = self::boundedReason(sprintf('Needs the service "%s", which this site does not have.', $unknown));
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
            $this->pruneOthers($container, $owners, $removed, $broken);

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

        ksort($broken);
        $container->setParameter(self::PARAMETER, $broken);
    }

    /**
     * Whether Symfony would keep the service, and so fail the build on its error: it is public, carries a tag that a later pass
     * collects, or another service needs it.
     *
     * @param string $id The service's id
     * @param Definition $definition The service's definition
     * @param array<string, true> $needed the ids other services need, as neededIds() gives them
     * @return bool True when Symfony would keep the service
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
     * @param ContainerBuilder $container The container being compiled
     * @return array<string, true> the ids, as keys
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
     * The first id the definition cannot do without that the container has no service or alias for, or null.
     *
     * @param ContainerBuilder $container The container being compiled
     * @param Definition $definition The definition whose references are checked
     * @return string|null The id that is missing; null when every reference can be met
     */
    private function firstUnknownReference(ContainerBuilder $container, Definition $definition): ?string
    {
        foreach ($this->references($definition) as $reference) {
            if ($reference->getInvalidBehavior() === ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE && !$container->has((string) $reference)) {
                return (string) $reference;
            }
        }

        return null;
    }

    /**
     * Removes the aliases to removed services (and aliases to those), counting each as removed.
     *
     * @param ContainerBuilder $container The container being compiled
     * @param array<string, string> $removed removed service id => plugin name; the removed aliases are added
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
     * Takes removed services out of every definition that is not a plugin's: method calls that pass one are dropped, and lists and
     * locators lose it. A hidden definition Symfony generated that still needs one directly is removed too, until none is left; a core
     * definition that needs one directly fails the build.
     *
     * @param ContainerBuilder $container The container being compiled
     * @param array<string, string> $owners  the plugin services still in the container
     * @param array<string, string> $removed removed service id => plugin name; the generated services and the aliases that go with them are added
     * @param array<string, string> $broken  plugin name => why it was left out
     */
    private function pruneOthers(ContainerBuilder $container, array $owners, array &$removed, array $broken): void
    {
        do {
            $changed = false;
            foreach ($container->getDefinitions() as $id => $definition) {
                if (isset($owners[$id]) || !$this->pruneDefinition($definition, $removed)) {
                    continue;
                }
                if (str_starts_with($id, '.')) {
                    $container->removeDefinition($id);
                    $removed[$id] = $removed[$this->firstRemovedReference($definition, $removed) ?? ''] ?? '';
                    $changed = true;
                    continue;
                }
                $missing = (string) $this->firstRemovedReference($definition, $removed);
                $plugin = $removed[$missing] ?? '';
                throw new LogicException(sprintf(
                    'The service "%s" needs "%s" of the plugin %s, which could not be loaded (%s). Remove the plugin: delete or move its folder.',
                    $id,
                    $missing,
                    $plugin,
                    $broken[$plugin] ?? ''
                ));
            }
            $this->removeAliases($container, $removed);
        } while ($changed);
    }

    /**
     * Prunes the definition (see pruneOthers()) and says whether it still needs a removed service directly.
     *
     * @param Definition $definition The definition to take removed services out of; it is changed in place
     * @param array<string, string> $removed removed service id => plugin name
     * @return bool True when it still needs a removed service directly (a constructor argument, a property, a factory or a configurator)
     */
    private function pruneDefinition(Definition $definition, array $removed): bool
    {
        if ($this->firstRemovedReference($definition, $removed) === null) {
            return false;
        }
        $direct = false;
        $calls = [];
        foreach ($definition->getMethodCalls() as $call) {
            // A call is dropped when it passes a removed service itself (`addExtension()`); a list it passes only loses it.
            $arguments = $call[1] ?? [];
            foreach ($arguments as $key => $argument) {
                $arguments[$key] = $this->prune($argument, $removed);
                if ($arguments[$key] === $this->gone) {
                    continue 2;
                }
            }
            $call[1] = $arguments;
            $calls[] = $call;
        }
        $definition->setMethodCalls($calls);

        $arguments = $definition->getArguments();
        foreach ($arguments as $key => $argument) {
            $pruned = $this->prune($argument, $removed);
            if ($pruned === $this->gone) {
                $direct = true;
            } else {
                $arguments[$key] = $pruned;
            }
        }
        $definition->setArguments($arguments);

        $properties = $definition->getProperties();
        foreach ($properties as $name => $property) {
            $pruned = $this->prune($property, $removed);
            if ($pruned === $this->gone) {
                $direct = true;
            } else {
                $properties[$name] = $pruned;
            }
        }
        $definition->setProperties($properties);

        foreach ([$definition->getFactory(), $definition->getConfigurator()] as $callable) {
            if ($this->firstRemovedReferenceIn($callable, $removed) !== null) {
                $direct = true;
            }
        }

        return $direct;
    }

    /**
     * The value with removed services taken out of its lists and locators, or $this->gone when the value itself is (or directly needs)
     * a removed service.
     *
     * @param mixed $value A reference, definition, argument value, list, or any other value
     * @param array<string, string> $removed removed service id => plugin name
     * @return mixed The value, pruned; `$this->gone` when the value itself needs a removed service
     */
    private function prune(mixed $value, array $removed): mixed
    {
        if ($value instanceof Reference) {
            return isset($removed[(string) $value]) && $value->getInvalidBehavior() === ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE ? $this->gone : $value;
        }
        if ($value instanceof ServiceClosureArgument) {
            return $this->firstRemovedReferenceIn($value->getValues(), $removed) !== null ? $this->gone : $value;
        }
        if ($value instanceof Definition) {
            return $this->pruneDefinition($value, $removed) ? $this->gone : $value;
        }
        if ($value instanceof ArgumentInterface) {
            $value->setValues($this->pruneList($value->getValues(), $removed));

            return $value;
        }
        if (is_array($value)) {
            return $this->pruneList($value, $removed);
        }

        return $value;
    }

    /**
     * @param array<mixed>          $list    the list to take removed services out of
     * @param array<string, string> $removed removed service id => plugin name
     *
     * @return array<mixed> the list without them
     */
    private function pruneList(array $list, array $removed): array
    {
        $isList = array_is_list($list);
        foreach ($list as $key => $item) {
            $pruned = $this->prune($item, $removed);
            if ($pruned === $this->gone) {
                unset($list[$key]);
            } else {
                $list[$key] = $pruned;
            }
        }

        return $isList ? array_values($list) : $list;
    }

    /**
     * The first removed id the definition cannot do without, or null.
     *
     * @param Definition $definition The definition to look in
     * @param array<string, string> $removed removed service id => plugin name
     * @return string|null The id of the removed service; null when it needs none
     */
    private function firstRemovedReference(Definition $definition, array $removed): ?string
    {
        return $this->firstRemovedReferenceIn($definition, $removed);
    }

    /**
     * The first removed id a value cannot do without, or null.
     *
     * @param mixed $value A definition, reference, argument value, list or callable to look in
     * @param array<string, string> $removed removed service id => plugin name
     * @return string|null The id of the removed service; null when it needs none
     */
    private function firstRemovedReferenceIn(mixed $value, array $removed): ?string
    {
        foreach ($this->references($value) as $reference) {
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
     * @param mixed $value A definition, reference, argument value or list to look in
     * @return list<Reference> The references found, in the order they are met; empty when there are none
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
     * @param ContainerBuilder $container The container being compiled
     * @param array<string, string> $removed removed service id => plugin name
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

    /**
     * The reason with its control characters replaced and cut to MAX_REASON bytes, as it is shown to the administrator and logged.
     *
     * @param string $reason The reason a plugin was left out
     * @return string The reason, safe to show and log, at most MAX_REASON bytes
     */
    public static function boundedReason(string $reason): string
    {
        $reason = LogText::plain($reason);

        return strlen($reason) > self::MAX_REASON ? mb_strcut($reason, 0, self::MAX_REASON - 3, 'UTF-8') . '...' : $reason;
    }
}
