<?php

namespace Idno\Core;

use Idno\Common\Entity;

/**
 * The queue the site puts work on when it need not happen during the request, such as sending a webmention or delivering
 * a post to other servers. Reach the site's queue with `site()->queue()`.
 *
 * A queue either runs each event at once in the caller's request, or stores it for a worker (`isAsynchronous()` says
 * which). Code that enqueues must work either way, and must not rely on the event having run when `enqueue()` returns.
 * Entities in the event data are stored as their record ids and loaded again when the event runs.
 */
abstract class EventQueue extends \Idno\Common\Component
{

    /**
     * Enqueue an event for processing.
     *
     * @param  string $queueName the named queue to put this event on (currently unused)
     * @param  string $eventName the name of the event, e.g. "webmention/send"
     * @param  array  $eventData the data sent to the event when it is triggered.
     * @param  string|null|false $runAsUser the record id of the user the event runs as (the logged-in user's when empty; false: nobody, whoever is logged in)
     * @return string|false an ID that can be used to query the job status; false when the event could not be queued
     */
    abstract function enqueue($queueName, $eventName, array $eventData, $runAsUser = null);

    /**
     * Enqueue an event for a worker to run after a delay (a retry that must not hammer a server that is down). Where events run at once there is no
     * later: nothing is queued and false is returned, and the caller tries again at its next natural opportunity.
     *
     * @param  string $eventName    the name of the event
     * @param  array  $eventData    the data sent to the event when it is triggered
     * @param  int    $delaySeconds how long the worker waits before it takes the event
     * @param  string|null|false $runAsUser as for enqueue(); nobody by default
     * @return string|false the job's ID, or false when it was not queued
     */
    function enqueueLater($eventName, array $eventData, $delaySeconds, $runAsUser = false)
    {
        return false;
    }

    /**
     * Whether events are queued for a worker to run later (true) or run at once, in the caller's
     * request (false). A plugin that needs the worker (ActivityPub) asks this.
     *
     * @return bool True when events wait for a worker, false when they run at once (this base class answers false)
     */
    function isAsynchronous()
    {
        return false;
    }

    /**
     * Check whether a previously enqueued job has completed.
     *
     * @param  string $jobId the ID of the job returned from enqueue()
     * @return boolean true when the job has run
     */
    abstract function isComplete($jobId);

    /**
     * Retrieve the result of a completed job by its ID.
     *
     * @param  string $jobId the ID of the job returned from enqueue()
     * @return mixed What the event's listeners returned, or null when there is no result for the ID
     */
    abstract function getResult($jobId);

    /**
     * Convert a JSON object to a string, replacing any Entity with a stand-in that names it by its record id.
     *
     * @param  array $args The event data, which may hold entities at any depth
     * @return string The data as JSON
     */
    function serialize($args)
    {
        return json_encode($this->convertEntitiesToIDs($args), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Convert a string back to a JSON object, restoring Entities from their stand-ins.
     *
     * @param  string $str JSON written by serialize()
     * @return array The data, with the entities loaded again
     */
    function deserialize($str)
    {
        return $this->convertIDsToEntities(json_decode($str, true));
    }

    /**
     * Replaces every Entity in the data (at any depth) with an array naming its class and record id, so the data can be
     * written as JSON.
     *
     * @param  array $args The event data, which may hold entities at any depth
     * @return array The same data, each entity replaced by an array of its class and record id
     */
    function convertEntitiesToIDs($args)
    {
        $result = [];
        foreach ($args as $key => $value) {
            if ($value instanceof Entity) {
                $value = [
                    '_class' => $value->getClass(),
                    'id'     => $value->getID(),
                ];
            } else if (is_array($value)) {
                $value = $this->convertEntitiesToIDs($value);
            }
            $result[$key] = $value;
        }
        return $result;
    }

    /**
     * Loads the Entities that convertEntitiesToIDs() replaced. A stand-in whose class is not an entity class, or that has
     * no usable id, becomes null; a record that no longer exists also gives null.
     *
     * @param  array $args Data in which entities were replaced by convertEntitiesToIDs()
     * @return array The same data, with each stand-in replaced by its entity (or null)
     */
    function convertIDsToEntities($args)
    {
        $result = [];
        foreach ($args as $key => $value) {
            if (is_array($value)) {
                if (isset($value['_class'])) {
                    $class = $value['_class'];
                    if (!is_string($class) || !is_a($class, Entity::class, true)) {
                        $value = null;
                    } else if (isset($value['id']) && is_string($value['id'])) {
                        $value = $class::getByID($value['id']);
                    } else {
                        // (a stand-in names its record by id: one that does not names nothing)
                        $value = null;
                    }
                } else {
                    $value = $this->convertIDsToEntities($value);
                }
            }
            $result[$key] = $value;
        }
        return $result;
    }


}
