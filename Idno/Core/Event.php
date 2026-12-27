<?php

    /**
     * Event class to handle data transport during event triggering
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * The object a listener receives when an event is triggered: a bag of data going in and a single response coming out.
     *
     * You rarely build one yourself. `site()->events()->triggerEvent('name', $data)` makes it, hands it to every
     * listener registered for that name, and returns the response. A listener reads what the caller passed with `data()`
     * and answers with `setResponse()`, or changes the data in place because `data()` returns it by reference:
     *
     *     site()->events()->addListener('save', function (\Idno\Core\Event $event) {
     *         $object = $event->data()['object'];
     *         $event->setResponse(true);
     *     });
     *
     * It is also a Symfony event, so listeners that the container registers hear it too.
     */
    class Event extends \Symfony\Contracts\EventDispatcher\Event
    {

        protected $data = array();
        protected $dispatcher = null;
        protected $response = true;
        protected ?\Closure $keepResponse = null;

        /**
         * @param array $data What the caller passes to the listeners. Also takes the site's event dispatcher at construction.
         */
        function __construct($data = array())
        {
            $this->data       = $data;
            $this->dispatcher = site()->events();
        }

        /**
         * Returns the data the event was triggered with, by reference, so a listener can change it for the listeners after it
         * and for the caller.
         *
         * @return array<string, mixed> The event's data, by reference
         */
        function &data()
        {
            return $this->data;
        }

        /**
         * Returns the response held so far, by reference: the default the event was triggered with until a listener sets another.
         *
         * @return mixed The response held so far, by reference
         */
        function &response()
        {
            return $this->response;
        }

        /**
         * Set the response variable associated with this event.
         *
         * When the event was triggered with a rule for the response it keeps (`keepResponseWhen()`) and the response set so far is one the rule
         * accepts, nothing is set and the KEPT response is returned; otherwise the value set is returned.
         *
         * @param  mixed $value The response to hold
         * @return mixed the response now held (the value given, or the kept one)
         */
        function setResponse($value)
        {
            // an event triggered with a rule for the response it keeps (`keepResponseWhen()`): the first answer the rule accepts stays
            if ($this->keepResponse !== null && ($this->keepResponse)($this->response)) {
                return $this->response;
            }

            return $this->response = $value;
        }

        /**
         * Sets the rule for the response this event keeps: while the response set so far is one the rule accepts, `setResponse()`
         * leaves it alone, so the first listener to give an acceptable answer wins and a later one cannot replace or erase it.
         *
         * @param \Closure(mixed): bool $keep Given the response so far
         */
        function keepResponseWhen(\Closure $keep): void
        {
            $this->keepResponse = $keep;
        }

        /**
         * Copied from the entity classes: answers isset() and empty() on an undeclared property from an `$attributes` array.
         * An event has no such array, so this always returns false.
         *
         * @param  string $name The name of the property that was asked about
         * @return bool Always false: an event has no attributes
         */

        function __isset($name)
        {
            if (!empty($this->attributes[$name])) {
                return true;
            }

            return false;
        }

    }

}

