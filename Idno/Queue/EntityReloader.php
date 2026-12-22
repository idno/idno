<?php

declare(strict_types=1);

namespace Idno\Queue;

/**
 * Gives LegacyQueueDrain the current copy of an entity an earlier queue stored inside an event's data: the copy was serialised before the upgrade turned the
 * references in the record (its owner, its readers) into record ids, and the event would run with the old ones. The adapter is Idno\Legacy\LegacyEntityReloader.
 */
interface EntityReloader
{
    /**
     * The entity as the database holds it now (found by its `_id`), or the object given when it is no entity, has no `_id`, or the record is gone.
     */
    public function reload(object $value): object;
}
