<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Queue\EntityCache;

/**
 * The queue's EntityCache over the legacy entity cache (Entity::clearEntityCache()).
 */
final class LegacyEntityCache implements EntityCache
{
    /**
     * Forgets every entity the legacy entity cache holds, so the next read goes to the store.
     */
    public function clear(): void
    {
        Entity::clearEntityCache();
    }
}
