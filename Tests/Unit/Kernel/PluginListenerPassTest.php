<?php

declare(strict_types=1);

namespace Tests\Unit\Kernel;

use Idno\Kernel\Compiler\PluginIsolationPass;
use Idno\Kernel\Compiler\PluginListenerPass;
use Idno\Kernel\PluginGate;
use Idno\Kernel\PluginListener;
use Idno\Kernel\RenamedEvents;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\DependencyInjection\RegisterListenersPass;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * How the container's listeners of plugins and of renamed events reach the event dispatcher.
 */
final class PluginListenerPassTest extends TestCase
{
    // Catches: a plugin's subscriber not heard, or a listener of an event's earlier name heard twice or under the wrong method.
    public function testPluginSubscribersAndListenersOfAnEarlierNameAreRegisteredOnceUnderTheirMethods(): void
    {
        $earlier = (string) array_key_first(RenamedEvents::NAMES);
        $today = RenamedEvents::NAMES[$earlier];

        $container = new ContainerBuilder();
        $container->register('event_dispatcher', EventDispatcher::class);
        $container->register('open_gate', OpenGate::class);
        $container->setAlias(PluginGate::class, 'open_gate');
        $container->register('plugin.subscriber', PluginSubscriber::class)
            ->addTag(PluginIsolationPass::TAG, ['name' => 'Fixture'])
            ->addTag('kernel.event_subscriber');
        // A class-level listener of the earlier name (no method: `__invoke`, as the class has no method named for that name), and the same
        // method on today's name.
        $container->register('core.listener', CoreListener::class)
            ->addTag('kernel.event_listener', ['event' => $earlier])
            ->addTag('kernel.event_listener', ['event' => $today, 'method' => '__invoke']);

        (new PluginListenerPass())->process($container);
        (new RegisterListenersPass())->process($container);

        $calls = [];
        foreach ($container->getDefinition('event_dispatcher')->getMethodCalls() as [$method, $arguments]) {
            $this->assertSame('addListener', $method);
            [$event, [$service, $listener], $priority] = $arguments;
            $this->assertInstanceOf(ServiceClosureArgument::class, $service);
            $calls[] = [$event, (string) $service->getValues()[0], $listener, $priority];
        }
        $this->assertSame([[$today, 'core.listener', '__invoke', 0], ['fixture/event', '.idno.plugin_listener.plugin.subscriber.0', '__invoke', 5]], $calls);
        $this->assertSame(PluginListener::class, $container->getDefinition('.idno.plugin_listener.plugin.subscriber.0')->getClass());
    }
}

/** A plugin gate that has every plugin enabled. */
final class OpenGate implements PluginGate
{
    /** Always true. */
    public function isEnabled(string $plugin): bool
    {
        return true;
    }
}

/** An event subscriber that belongs to a plugin and listens to `fixture/event`. */
final class PluginSubscriber implements EventSubscriberInterface
{
    /** Listens to `fixture/event` with the method `onFixture` at priority 5. */
    public static function getSubscribedEvents(): array
    {
        return ['fixture/event' => ['onFixture', 5]];
    }

    /** The listener of `fixture/event`; does nothing. */
    public function onFixture(): void
    {
    }
}

/** A listener of the core (not a plugin's) that is invoked as a class. */
final class CoreListener
{
    /** The listener's default method; does nothing. */
    public function __invoke(): void
    {
    }

    /** The method Symfony would pick for today's name when a tag names none. */
    public function onWebsubPing(): void
    {
    }
}
