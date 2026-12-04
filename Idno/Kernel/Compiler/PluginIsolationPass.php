<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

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
 * config/services.php found it so (its code did not load: the parameter `idno.broken_plugins` names it already), or when one of its
 * services that would be used has an error the container recorded on it (an argument that cannot be autowired, a parent class that
 * does not exist, a listener Symfony could not register: PluginListenerPass::recordErrors(), a command that cannot be one: PluginCommandPass::recordErrors()) or needs a service id the container does
 * not have. A service is used when it is public, carries a tag a later pass collects (a listener, a command, a controller), or another
 * service needs it; an unused one is removed by Symfony as any unused service is. Every service of a broken plugin is removed, with the aliases to it; then, until nothing changes, every plugin whose
 * services need a removed one is broken too ("Needs <X>, which could not be loaded.").
 *
 * Some of Symfony's collectors (Twig extensions, argument value resolvers, Messenger handlers, ...) run before this pass and have put
 * a removed service into a core service already: a method call that passes it (`addExtension()`) is dropped, and it is taken out of
 * the lists and locators that hold it (a call that passes such a list keeps the rest); a definition Symfony generated around it (a
 * hidden id, starting with a dot) is removed with it. A removed service that decorated another (`#[AsDecorator]`) has its decoration
 * undone first, with what PluginDecoratorsPass noted: the decorated service is put back, with its tags.
 * Only a core service that takes a plugin's service directly (a constructor argument, a property, a factory) fails the build, with a
 * message naming the plugin and how to remove it. The passes that collect listeners, commands and controllers run after this one
 * (TYPE_BEFORE_REMOVING, priority 100; theirs are at 0) and never see a removed service. The reasons go into the parameter
 * `idno.broken_plugins` (plugin name => reason). Registered by Idno\Kernel::build(); not a service.
 */
final class PluginIsolationPass implements CompilerPassInterface
{
    public const PARAMETER = 'idno.broken_plugins';

    public const TAG = 'idno.plugin';

    /** The longest reason, in bytes: it is shown to the site's administrator and written to the log. */
    private const MAX_REASON = 300;

    private readonly \stdClass $gone;

    public function __construct()
    {
        $this->gone = new \stdClass();
    }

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
        /** @var array<string, list<string>> $decorators decorator id => its own tag names */
        $decorators = [];
        if ($container->hasParameter(PluginDecoratorsPass::PARAMETER)) {
            $decorators = (array) $container->getParameter(PluginDecoratorsPass::PARAMETER);
            $container->getParameterBag()->remove(PluginDecoratorsPass::PARAMETER);
        }
        if ($container->hasParameter(PluginDecoratorsPass::KEPT_TAGS)) {
            $container->getParameterBag()->remove(PluginDecoratorsPass::KEPT_TAGS);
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
                $broken[$plugin] = $this->bounded('A service could not be set up: ' . (string) reset($errors));
                continue;
            }
            $unknown = $this->firstUnknownReference($container, $definition);
            if ($unknown !== null) {
                $broken[$plugin] = $this->bounded(sprintf('Needs the service "%s", which this site does not have.', $unknown));
            }
        }

        /** @var array<string, string> $removed removed id => plugin name */
        $removed = [];
        $toRemove = array_keys($broken);
        while ($toRemove !== []) {
            foreach ($owners as $id => $plugin) {
                if (in_array($plugin, $toRemove, true)) {
                    $this->undoDecoration($container, $id, $decorators);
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
     * The first id the definition cannot do without that the container has no service or alias for, or null.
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
     * Undoes the decoration a plugin's service applied (`#[AsDecorator]`), before the service is removed: the decorated id points at the
     * service it decorated again, which gets back the tags Symfony moved onto the decorator; a decorator that wrapped this one loses the
     * tags it took from it.
     *
     * @param array<string, list<string>> $decorators
     */
    private function undoDecoration(ContainerBuilder $container, string $id, array $decorators): void
    {
        $definition = $container->getDefinition($id);
        $inner = $definition->innerServiceId;
        if (!isset($decorators[$id]) || $inner === null || !$container->has($inner)) {
            return;
        }
        $own = $decorators[$id];

        // Symfony has already resolved aliases to aliases, and pointed the references to the decorated id (and an outer decorator's to
        // its inner one) at this service: they all go to the service it decorates.
        $replacement = $inner;
        while ($container->hasAlias($replacement)) {
            $replacement = (string) $container->getAlias($replacement);
        }
        $pointing = [];
        foreach ($container->getAliases() as $alias => $target) {
            if ((string) $target === $id) {
                $pointing[] = $alias;
                $container->setAlias($alias, $replacement)->setPublic($target->isPublic());
            }
        }
        foreach ($container->getDefinitions() as $other => $otherDefinition) {
            if ($other !== $id) {
                $this->replaceReferences($otherDefinition, $id, $replacement);
            }
        }
        foreach ($decorators as $outerId => $outer) {
            if ($container->hasDefinition($outerId) && in_array($container->getDefinition($outerId)->innerServiceId, $pointing, true)) {
                foreach (array_diff($own, $outer, [self::TAG]) as $tag) {
                    $container->getDefinition($outerId)->clearTag($tag);
                }
            }
        }

        $restored = $container->findDefinition($inner);
        foreach ($definition->getTags() as $tag => $entries) {
            // `container.decorator` marks the outermost decorator, which the restored service may be.
            if (in_array($tag, $own, true) || ($tag === 'container.decorator' && $restored->innerServiceId === null)) {
                continue;
            }
            foreach ($entries as $attributes) {
                $restored->addTag($tag, $attributes);
            }
        }
    }

    /**
     * Points every reference to $from in the value (a definition, its arguments, or a part of them) at $to.
     */
    private function replaceReferences(mixed $value, string $from, string $to): mixed
    {
        if ($value instanceof Reference) {
            return (string) $value === $from ? new Reference($to, $value->getInvalidBehavior()) : $value;
        }
        if ($value instanceof Definition) {
            $value->setArguments($this->replaceReferences($value->getArguments(), $from, $to));
            $value->setProperties($this->replaceReferences($value->getProperties(), $from, $to));
            $value->setMethodCalls($this->replaceReferences($value->getMethodCalls(), $from, $to));
            $factory = $value->getFactory();
            if (is_array($factory)) {
                $value->setFactory($this->replaceReferences($factory, $from, $to));
            }
            $configurator = $value->getConfigurator();
            if (is_array($configurator)) {
                $value->setConfigurator($this->replaceReferences($configurator, $from, $to));
            }

            return $value;
        }
        if ($value instanceof ArgumentInterface) {
            $value->setValues($this->replaceReferences($value->getValues(), $from, $to));

            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->replaceReferences($item, $from, $to);
            }
        }

        return $value;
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
     * Takes removed services out of every definition that is not a plugin's: method calls that pass one are dropped, and lists and
     * locators lose it. A hidden definition Symfony generated that still needs one directly is removed too, until none is left; a core
     * definition that needs one directly fails the build.
     *
     * @param array<string, string> $owners  the plugin services still in the container
     * @param array<string, string> $removed
     * @param array<string, string> $broken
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
     * @param array<string, string> $removed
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
     * @param array<string, string> $removed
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
     * @param array<mixed>          $list
     * @param array<string, string> $removed
     *
     * @return array<mixed>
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
     * @param array<string, string> $removed
     */
    private function firstRemovedReference(Definition $definition, array $removed): ?string
    {
        return $this->firstRemovedReferenceIn($definition, $removed);
    }

    /**
     * @param array<string, string> $removed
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
