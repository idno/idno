<?php

namespace Idno\Entities {

    /**
     * An event waiting in a named queue to be handled by the queue worker later (a webmention to send, a post to
     * syndicate). It is stored as a record, so the queue survives between requests. Its `queue` property names the
     * queue (`default` when nobody says) and its `complete` property is set when it has been handled.
     *
     * Queue events belong to the system, not to a member: save them with `$overrideAccess` set to true.
     */
    #[\Idno\Storage\Attribute\AsEntity('queued_event')]
    #[\Idno\Storage\Attribute\IndexedField('queue')]
    class AsynchronousQueuedEvent extends \Idno\Entities\BaseObject
    {

        /**
         * Saves the event, putting it in the `default` queue when it has no queue.
         *
         * @param  bool $overrideAccess True to skip the check that the signed-in member may edit it (queue events have no owner to check)
         * @return mixed What Entity::save() returns
         */
        public function save($overrideAccess = false)
        {
            if (empty($this->queue)) {
                $this->queue = 'default';
            }

            return parent::save($overrideAccess);
        }

        /**
         * Gets the events of a queue that are not complete yet.
         *
         * @param  string $queue  The queue's name
         * @param  int    $limit  How many to return
         * @param  int    $offset How many to skip
         * @return array The events found
         */
        public static function getPendingFromQueue($queue = 'default', $limit = 10, $offset = 0)
        {
            return self::get(['queue' => $queue, 'complete' => ['$not' => ['$in' => [true]]]], [], $limit, $offset);
        }

        /**
         * Gets the events of a queue, complete or not.
         *
         * @param  string $queue  The queue's name
         * @param  int    $limit  How many to return
         * @param  int    $offset How many to skip
         * @return array The events found
         */
        public static function getFromQueue($queue = 'default', $limit = 10, $offset = 0)
        {
            return self::get(['queue' => $queue], [], $limit, $offset);
        }
    }

}
