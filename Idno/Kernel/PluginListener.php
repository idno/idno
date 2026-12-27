<?php

declare(strict_types=1);

namespace Idno\Kernel;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * A plugin's container listener (`#[AsEventListener]` on a class under its `Http/`, `Console/` or `Service/`), as the dispatcher holds it:
 * it calls the plugin's listener only while the plugin is on (`PluginGate`), so a plugin that is switched off, could not be loaded, or cannot
 * run yet (the installer, the upgrade) hears nothing. The listener is a lazy closure: the plugin's service is built only when it is called.
 * Made by `Idno\Kernel\Compiler\PluginListenerPass`; not a service of its own.
 */
final class PluginListener
{
    /**
     * Holds the plugin's listener, the plugin's name and the gate that says whether it is on.
     *
     * @param string   $plugin   the plugin's name, asked of the gate on every event
     * @param \Closure $listener the plugin's real listener, called with the event, its name and the dispatcher
     */
    public function __construct(
        private readonly string $plugin,
        private readonly \Closure $listener,
        private readonly PluginGate $gate,
    )
    {
    }

    /**
     * Passes the event to the plugin's listener when the plugin is on, and does nothing when it is off.
     */
    public function __invoke(object $event, string $name, EventDispatcherInterface $dispatcher): void
    {
        if ($this->gate->isEnabled($this->plugin)) {
            ($this->listener)($event, $name, $dispatcher);
        }
    }
}
