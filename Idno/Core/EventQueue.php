<?php

namespace Idno\Core;

use Idno\Common\Entity;

/**
 * Generic interface for queueing events that don't necessarily need
 * to be done synchronously, like sending or receiving webmentions.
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
     * @return bool
     */
    function isAsynchronous()
    {
        return false;
    }

    /**
     * Check whether a previously enqueued job has completed.
     *
     * @param  string $jobId the ID of the job returned from enqueue()
     * @return boolean
     */
    abstract function isComplete($jobId);

    /**
     * Retrieve the result of a completed job by its ID.
     *
     * @param  string $jobId the ID of the job returned from enqueue()
     * @return mixed
     */
    abstract function getResult($jobId);

    /**
     * Convert a JSON object to a string, replacing any Entity with a stand-in that names it by its record id.
     *
     * @param  array $args
     * @return string
     */
    function serialize($args)
    {
        return json_encode($this->convertEntitiesToIDs($args), JSON_UNESCAPED_SLASHES);
    }

    /**
     * Convert a string back to a JSON object, restoring Entities from their stand-ins.
     *
     * @param  string $str
     * @return array
     */
    function deserialize($str)
    {
        return $this->convertIDsToEntities(json_decode($str, true));
    }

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
