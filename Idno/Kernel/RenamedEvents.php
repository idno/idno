<?php

declare(strict_types=1);

namespace Idno\Kernel;

/**
 * Events that were renamed: the earlier name => the name the event has now.
 *
 * Both names are one event, for every kind of listener. A listener added under the earlier name (with
 * `Idno\Core\EventDispatcher::addListener()`, or a container listener: `Idno\Kernel\Compiler\PluginListenerPass`) is a listener of the event
 * under its name of today, and triggering the earlier name (which code written before the change does, and so does an event that was queued
 * before it) triggers that event. A listener added under both names is kept once, so it runs once. The earlier names are deprecated.
 */
final class RenamedEvents
{
    /**
     * @var array<string, string> earlier event name => current event name
     */
    public const NAMES = [
        'pubsubhubbub/ping' => 'websub/ping',
    ];
}
