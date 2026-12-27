<?php

/**
 * Event dispatcher class
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Core {

    /**
     * Where listeners are registered and events are triggered. Reach it with `site()->events()`.
     *
     * A plugin adds a listener with `addListener('event/name', $callable)` and a caller asks the listeners a question with
     * `triggerEvent('event/name', ['key' => $value])`, which returns whatever response the listeners left. It wraps a
     * Symfony dispatcher and maps events that were renamed onto their current names (see `RENAMED`).
     */
    class EventDispatcher
    {

        /**
         * Events that were renamed: the earlier name => the name the event has now (`Idno\Kernel\RenamedEvents`).
         *
         * Both names are one event. A listener added under the earlier name is added to the
         * event under its name of today, and triggering the earlier name (which code written
         * before the change does, and so does an event that was queued before it) triggers
         * that event. A listener added under both names is kept once, so it runs once.
         * The earlier names are deprecated.
         */
        const RENAMED = \Idno\Kernel\RenamedEvents::NAMES;

        /** @var \Symfony\Component\EventDispatcher\EventDispatcherInterface the Symfony dispatcher the events go through (the site's: see __construct()) */
        private $dispatcher;

        /** @var array<string, list<callable>> the listeners addListener() added to a renamed event, by its name of today */
        private array $renamedListeners = [];

        /**
         * The name an event has now: the name given, unless that event was renamed, in which case the new name.
         *
         * @param  string $event An event name, an earlier one or its current one
         * @return string The current name of the event
         */
        static function currentName($event)
        {
            return self::RENAMED[$event] ?? $event;
        }

        /**
         * @param \Symfony\Component\EventDispatcher\EventDispatcherInterface|null $dispatcher the dispatcher to dispatch on. The site's
         *        (`LegacyServiceFactory::events()`) is the kernel's own, undecorated, so that the container's listeners
         *        (`#[AsEventListener]`) hear the legacy events with the listeners added here, in one order; without one
         *        (tests), a dispatcher of its own.
         */
        public function __construct(?\Symfony\Component\EventDispatcher\EventDispatcherInterface $dispatcher = null)
        {
            $this->dispatcher = $dispatcher ?? new \Symfony\Component\EventDispatcher\EventDispatcher();
        }

        /**
         * Tells the system that callable $listener wants to be notified when
         * event $event is triggered. $priority is an optional integer
         * that specifies order priority; the higher the number, the earlier
         * in the chain $listener will be notified. A value that is not callable is ignored without a message, and so is a
         * second add of the same listener to a renamed event.
         *
         * @param string   $event    The name of the event to listen for (an earlier name is mapped to the current one)
         * @param callable $listener What to call when the event is triggered; it is given the Event
         * @param int      $priority Where the listener stands in the chain: the higher, the earlier
         */
        function addListener($event, $listener, $priority = 0)
        {
            if (is_callable($listener)) {
                $name = self::currentName($event);
                // Compared with what was added here only: asking the shared dispatcher would build every container listener of the event.
                if (in_array($name, self::RENAMED, true)) {
                    if (in_array($listener, $this->renamedListeners[$name] ?? [], true)) {
                        return;
                    }
                    $this->renamedListeners[$name][] = $listener;
                }
                $this->dispatcher->addListener($name, $listener, $priority);
            }
        }

        /**
         * Stops notifying $listener of $event (the callable that was given to addListener()).
         *
         * @param string   $event    The name of the event the listener was added to
         * @param callable $listener The callable that was given to addListener()
         */
        function removeListener($event, $listener)
        {
            $name = self::currentName($event);
            if (isset($this->renamedListeners[$name])) {
                $this->renamedListeners[$name] = array_values(array_filter($this->renamedListeners[$name], static fn ($added) => $added !== $listener));
            }
            $this->dispatcher->removeListener($name, $listener);
        }

        /**
         * Triggers an event: supply the event name and (optionally) an array of data, and get back the response the
         * listeners left. With no listener that sets one, the answer is $default. Counts the event in the site's statistics.
         *
         * @param  string $eventName The name of the event to trigger
         * @param  array  $data      Data to pass to the event
         * @param  mixed  $default   Default response
         * @param  \Closure|null $keepResponse A rule for the response the event keeps (`Event::keepResponseWhen()`): the first answer it
         *                                     accepts stays, whatever a later listener sets
         * @return mixed The response the listeners left, or $default
         */
        function triggerEvent(string $eventName, $data = array(), $default = true, ?\Closure $keepResponse = null)
        {
            $eventName = self::currentName($eventName);

            $stats = \Idno\Core\Idno::site()->statistics();
            if (!empty($stats)) {
                $stats->increment("event.$eventName");
            }

            $event = new Event($data);
            $event->setResponse($default);
            if ($keepResponse !== null) {
                $event->keepResponseWhen($keepResponse);
            }
            $event = $this->dispatcher->dispatch($event, $eventName);

            return $event->response();
        }

        /**
         * Dispatches an Event you already built, under the event's current name. Use `triggerEvent()` unless you need to keep
         * the Event afterward (to read data that listeners changed). Unlike `triggerEvent()` this does not count statistics,
         * and it needs an Event: the default of null is not usable.
         *
         * @param string           $eventName The name of the event; an earlier name is mapped to the current one
         * @param \Idno\Core\Event $event     The event to dispatch
         * @return object the event that was dispatched
         */
        function dispatch(string $eventName, ?Event $event = null)
        {
            return $this->dispatcher->dispatch($event, self::currentName($eventName));
        }
    }
}

