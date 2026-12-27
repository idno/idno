<?php

declare(strict_types=1);

namespace Idno\Kernel\Compiler;

use Idno\Kernel\PluginGate;
use Idno\Kernel\PluginListener;
use Idno\Kernel\RenamedEvents;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Makes the container's listeners of a plugin inert while the plugin is off, and every container listener of a renamed event hear it.
 *
 * A plugin's listener (`#[AsEventListener]`, or an `EventSubscriberInterface`, on a class under its `Http/`, `Console/` or `Service/`: the
 * services tagged `idno.plugin`) is given to Symfony's `RegisterListenersPass` as an `Idno\Kernel\PluginListener`, which calls the plugin's
 * method, through a lazy closure, only while `PluginGate::isEnabled()` says the plugin is on. Its tags are taken off the plugin's service.
 * A listener of an earlier event name (`Idno\Kernel\RenamedEvents`), a plugin's or core's, listens under the event's name of today, as
 * `Idno\Core\EventDispatcher::addListener()` does; one method on both names is kept once.
 *
 * Runs at `TYPE_BEFORE_REMOVING`, priority 50: after `PluginIsolationPass` (100), so that a plugin left out has no listener, and before
 * `RegisterListenersPass` (0). A plugin whose listener could not be registered (a method that does not exist or is not public, a subscriber
 * class that is not one, no event) is left out by the isolation pass, which asks recordErrors() first: Symfony would otherwise fail the
 * build, or the event, for every plugin. Registered by Idno\Kernel::build(); not a service.
 */
final class PluginListenerPass implements CompilerPassInterface
{
    private const LISTENER = 'kernel.event_listener';

    private const SUBSCRIBER = 'kernel.event_subscriber';

    /**
     * Records on each plugin service whose listeners cannot be registered why (`Definition::addError()`), so that `PluginIsolationPass` leaves
     * the plugin out. Called by that pass, before it looks for errors.
     */
    public static function recordErrors(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds(PluginIsolationPass::TAG)) as $id) {
            $definition = $container->getDefinition($id);
            if (!$definition->hasTag(self::LISTENER) && !$definition->hasTag(self::SUBSCRIBER)) {
                continue;
            }
            try {
                self::listenersOf($container, $definition);
            } catch (\InvalidArgumentException $e) {
                $definition->addError($e->getMessage());
            }
        }
    }

    /**
     * Wraps each plugin listener in a `PluginListener` that checks the plugin's on-switch, and renames the listeners
     * of renamed events to the event's current name.
     */
    public function process(ContainerBuilder $container): void
    {
        /** @var array<string, string> $plugins service id => plugin name */
        $plugins = [];
        foreach ($container->findTaggedServiceIds(PluginIsolationPass::TAG) as $id => $tags) {
            $plugins[$id] = (string) ($tags[0]['name'] ?? '');
        }

        foreach (array_keys($container->findTaggedServiceIds(self::SUBSCRIBER)) as $id) {
            if (!isset($plugins[$id])) {
                $this->renameSubscriber($container, $container->getDefinition($id));
            }
        }
        foreach (array_keys($container->findTaggedServiceIds(self::LISTENER)) as $id) {
            if (!isset($plugins[$id])) {
                $this->renameListener($container, $container->getDefinition($id));
            }
        }

        // The gate's own id: Symfony has already resolved the references to aliases, and removes a private alias next.
        $gate = PluginGate::class;
        while ($container->hasAlias($gate)) {
            $gate = (string) $container->getAlias($gate);
        }

        // In the order of the plugins' names, so that listeners of one priority run in an order that does not depend on the file system.
        uksort($plugins, static fn (string $a, string $b): int => [$plugins[$a], $a] <=> [$plugins[$b], $b]);
        foreach ($plugins as $id => $plugin) {
            $definition = $container->getDefinition($id);
            if (!$definition->hasTag(self::LISTENER) && !$definition->hasTag(self::SUBSCRIBER)) {
                continue;
            }
            $listeners = self::once(self::listenersOf($container, $definition));
            $definition->clearTag(self::LISTENER);
            $definition->clearTag(self::SUBSCRIBER);
            foreach ($listeners as $n => $listener) {
                $closure = (new Definition(\Closure::class))
                    ->setFactory([\Closure::class, 'fromCallable'])
                    ->setArguments([[new Reference($id), $listener['method']]])
                    ->setLazy(true);
                $container->setDefinition(
                    '.idno.plugin_listener.' . $id . '.' . $n,
                    (new Definition(PluginListener::class, [$plugin, $closure, new Reference($gate)]))
                        ->addTag(self::LISTENER, self::tag($listener['event'], '__invoke', $listener['priority'], $listener['dispatcher']))
                );
            }
        }
    }

    /**
     * A core listener tag of an earlier event name listens under the name of today (a method on both is kept once). A tag that names no
     * method keeps the one Symfony would have called for the earlier name.
     */
    private function renameListener(ContainerBuilder $container, Definition $definition): void
    {
        $tags = $definition->getTag(self::LISTENER);
        $renamed = false;
        foreach ($tags as $key => $attributes) {
            if (isset($attributes['event']) && is_string($attributes['event']) && isset(RenamedEvents::NAMES[$attributes['event']])) {
                if (!isset($attributes['method'])) {
                    $reflection = $container->getReflectionClass((string) $definition->getClass(), false);
                    if ($reflection !== null) {
                        $tags[$key]['method'] = self::methodFor($reflection, $attributes['event']);
                    }
                }
                $tags[$key]['event'] = RenamedEvents::NAMES[$attributes['event']];
                $renamed = true;
            }
        }
        if (!$renamed) {
            return;
        }
        $kept = [];
        foreach ($tags as $attributes) {
            if (!in_array($attributes, $kept, true)) {
                $kept[] = $attributes;
            }
        }
        $definition->clearTag(self::LISTENER);
        foreach ($kept as $attributes) {
            $definition->addTag(self::LISTENER, $attributes);
        }
    }

    /**
     * A core subscriber of an earlier event name is registered as the listener tags it stands for, under the names of today.
     */
    private function renameSubscriber(ContainerBuilder $container, Definition $definition): void
    {
        $class = $definition->getClass();
        $reflection = $class === null ? null : $container->getReflectionClass($class, false);
        if ($reflection === null || !$reflection->isSubclassOf(EventSubscriberInterface::class)) {
            // Symfony's pass says what is wrong with it.
            return;
        }
        $events = $reflection->getName()::getSubscribedEvents();
        if (array_intersect(array_keys($events), array_keys(RenamedEvents::NAMES)) === []) {
            return;
        }
        $listeners = self::once(self::renamed(self::subscriberListeners($container, $definition, $reflection)));
        $definition->clearTag(self::SUBSCRIBER);
        // Symfony ignored a listener tag without an event on a subscriber; it must not count once the subscriber tag is gone.
        $tags = array_filter($definition->getTag(self::LISTENER), static fn (array $attributes): bool => isset($attributes['event']));
        $definition->clearTag(self::LISTENER);
        foreach ($tags as $attributes) {
            $definition->addTag(self::LISTENER, $attributes);
        }
        foreach ($listeners as $listener) {
            $definition->addTag(self::LISTENER, self::tag($listener['event'], $listener['method'], $listener['priority'], $listener['dispatcher']));
        }
    }

    /**
     * The listeners a service's tags stand for, with the events under their names of today.
     *
     * @return list<array{event: string, method: string, priority: int, dispatcher: ?string}> One entry for each event of each listener; empty when the service has none
     *
     * @throws \InvalidArgumentException when one cannot be registered, saying why
     */
    private static function listenersOf(ContainerBuilder $container, Definition $definition): array
    {
        $class = (string) $definition->getClass();
        $reflection = $container->getReflectionClass($class, false);
        if ($reflection === null) {
            throw new \InvalidArgumentException(sprintf('The listener class %s cannot be found.', $class));
        }

        $listeners = [];
        foreach ($definition->getTag(self::LISTENER) as $attributes) {
            if (!isset($attributes['event'])) {
                if ($definition->hasTag(self::SUBSCRIBER)) {
                    continue;
                }
                $method = (string) ($attributes['method'] ?? '__invoke');
                $events = self::eventsOfType($reflection, $method);
            } else {
                $events = [(string) $attributes['event']];
                $method = isset($attributes['method']) ? (string) $attributes['method'] : self::methodFor($reflection, $events[0]);
            }
            self::assertListens($reflection, $method, $events[0]);
            foreach ($events as $event) {
                $listeners[] = [
                    'event' => $event,
                    'method' => $method,
                    'priority' => (int) ($attributes['priority'] ?? 0),
                    'dispatcher' => isset($attributes['dispatcher']) ? (string) $attributes['dispatcher'] : null,
                ];
            }
        }
        if ($definition->hasTag(self::SUBSCRIBER)) {
            array_push($listeners, ...self::subscriberListeners($container, $definition, $reflection));
        }

        return self::renamed($listeners);
    }

    /**
     * The listeners with each event under its name of today.
     *
     * @param  list<array{event: string, method: string, priority: int, dispatcher: ?string}> $listeners The listeners, with the event names as the tags give them
     * @return list<array{event: string, method: string, priority: int, dispatcher: ?string}> The same listeners, each with its event's current name
     */
    private static function renamed(array $listeners): array
    {
        foreach ($listeners as $key => $listener) {
            $listeners[$key]['event'] = RenamedEvents::NAMES[$listener['event']] ?? $listener['event'];
        }

        return $listeners;
    }

    /**
     * The listeners a subscriber stands for (`getSubscribedEvents()`), once for each dispatcher its tags name.
     *
     * @param  ContainerBuilder         $container  The container the service is in
     * @param  Definition               $definition The service's definition, whose subscriber tags name the dispatchers
     * @param  \ReflectionClass<object> $reflection The subscriber's class, which must implement EventSubscriberInterface
     * @return list<array{event: string, method: string, priority: int, dispatcher: ?string}> One entry for each method and each dispatcher; the dispatcher is null when the tags name none
     *
     * @throws \InvalidArgumentException when the class is not a subscriber, fails to say what it subscribes to, or names a method that is not a listener
     */
    private static function subscriberListeners(ContainerBuilder $container, Definition $definition, \ReflectionClass $reflection): array
    {
        if (!$reflection->isSubclassOf(EventSubscriberInterface::class)) {
            throw new \InvalidArgumentException(sprintf('%s is registered as an event subscriber but does not implement %s.', $reflection->getName(), EventSubscriberInterface::class));
        }
        try {
            $subscribed = $reflection->getName()::getSubscribedEvents();
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException(sprintf('%s::getSubscribedEvents() failed: %s', $reflection->getName(), $e->getMessage()));
        }
        $dispatchers = [];
        foreach ($definition->getTag(self::SUBSCRIBER) as $attributes) {
            if (isset($attributes['dispatcher'])) {
                $dispatchers[(string) $attributes['dispatcher']] = (string) $attributes['dispatcher'];
            }
        }
        $dispatchers = $dispatchers === [] ? [null] : array_values($dispatchers);

        $listeners = [];
        foreach ($subscribed as $event => $params) {
            if (is_string($params)) {
                $methods = [[$params, 0]];
            } elseif (is_array($params) && is_string($params[0] ?? null)) {
                $methods = [[$params[0], $params[1] ?? 0]];
            } elseif (is_array($params)) {
                $methods = array_map(static fn (mixed $listener): array => is_array($listener) ? [(string) ($listener[0] ?? ''), $listener[1] ?? 0] : [(string) $listener, 0], $params);
            } else {
                throw new \InvalidArgumentException(sprintf('%s::getSubscribedEvents() gives the event "%s" no method.', $reflection->getName(), $event));
            }
            foreach ($methods as [$method, $priority]) {
                self::assertListens($reflection, $method, (string) $event);
                foreach ($dispatchers as $dispatcher) {
                    $listeners[] = ['event' => (string) $event, 'method' => $method, 'priority' => (int) $priority, 'dispatcher' => $dispatcher];
                }
            }
        }

        return $listeners;
    }

    /**
     * The method Symfony calls for an event when the tag names none: `on<Event>`, else `__invoke`.
     *
     * @param \ReflectionClass<object> $reflection The listener's class
     * @param string                  $event      The name of the event
     */
    private static function methodFor(\ReflectionClass $reflection, string $event): string
    {
        $method = 'on' . preg_replace_callback(['/(?<=\b|_)[a-z]/i', '/[^a-z0-9]/i'], static fn (array $matches): string => strtoupper($matches[0]), $event);
        $method = (string) preg_replace('/[^a-z0-9]/i', '', $method);

        return $reflection->hasMethod($method) || !$reflection->hasMethod('__invoke') ? $method : '__invoke';
    }

    /**
     * The events a listener without an event name listens to: the classes its first parameter declares.
     *
     * @param  \ReflectionClass<object> $reflection The listener's class
     * @param  string                  $method     The listener method whose first parameter is read
     * @return non-empty-list<string> The event classes the first parameter's type names, more than one for a union type
     *
     * @throws \InvalidArgumentException when the method cannot be a listener, or its first parameter declares no event class
     */
    private static function eventsOfType(\ReflectionClass $reflection, string $method): array
    {
        self::assertListens($reflection, $method, '');
        $type = $reflection->getMethod($method)->getParameters()[0]?->getType();
        $types = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];
        $events = [];
        foreach ($types as $one) {
            if ($one instanceof \ReflectionNamedType && !$one->isBuiltin()) {
                $events[] = $one->getName();
            }
        }
        if ($events === []) {
            throw new \InvalidArgumentException(sprintf('The listener %s::%s() names no event, and its first parameter declares no event class.', $reflection->getName(), $method));
        }

        return $events;
    }

    /**
     * Checks that a method can be registered as a listener.
     *
     * @param \ReflectionClass<object> $reflection The listener's class
     * @param string                  $method     The method to check
     * @param string                  $event      The name of the event it listens to, for the message; empty when the method is to name its own events
     *
     * @throws \InvalidArgumentException when the method cannot be called as a listener
     */
    private static function assertListens(\ReflectionClass $reflection, string $method, string $event): void
    {
        $for = $event === '' ? '' : sprintf(' of the event "%s"', $event);
        if ($method === '' || !$reflection->hasMethod($method)) {
            throw new \InvalidArgumentException(sprintf('The listener %s::%s()%s does not exist.', $reflection->getName(), $method, $for));
        }
        $reflected = $reflection->getMethod($method);
        if (!$reflected->isPublic() || $reflected->isAbstract()) {
            throw new \InvalidArgumentException(sprintf('The listener %s::%s()%s cannot be called: it is not public.', $reflection->getName(), $method, $for));
        }
        if ($event === '' && $reflected->getNumberOfParameters() === 0) {
            throw new \InvalidArgumentException(sprintf('The listener %s::%s() names no event, and has no parameter to declare one.', $reflection->getName(), $method));
        }
    }

    /**
     * The listeners with a method listening twice to one renamed event (under both of its names) kept once.
     *
     * @param  list<array{event: string, method: string, priority: int, dispatcher: ?string}> $listeners The listeners, with renamed events under their current names
     * @return list<array{event: string, method: string, priority: int, dispatcher: ?string}> The listeners without the repeats of a renamed event
     */
    private static function once(array $listeners): array
    {
        $seen = [];
        $kept = [];
        foreach ($listeners as $listener) {
            $key = $listener['event'] . "\0" . $listener['method'] . "\0" . $listener['dispatcher'];
            if (in_array($listener['event'], RenamedEvents::NAMES, true)) {
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }
            $kept[] = $listener;
        }

        return $kept;
    }

    /**
     * The attributes of a listener tag.
     *
     * @param  string      $event      The name of the event
     * @param  string      $method     The method that listens
     * @param  int         $priority   The listener's priority; higher runs first
     * @param  string|null $dispatcher The dispatcher the listener is for; null for the default one
     * @return array<string, int|string> The tag's attributes; `dispatcher` is present only when one is named
     */
    private static function tag(string $event, string $method, int $priority, ?string $dispatcher): array
    {
        $tag = ['event' => $event, 'method' => $method, 'priority' => $priority];
        if ($dispatcher !== null) {
            $tag['dispatcher'] = $dispatcher;
        }

        return $tag;
    }
}
