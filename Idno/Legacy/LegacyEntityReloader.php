<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Queue\EntityReloader;

/**
 * The queue drain's EntityReloader over the legacy entities: an Entity is read again by its `_id`, whatever its access (the event ran as the member that
 * queued it, and runs again as them), and a record that is gone leaves the entity as it was queued.
 */
final class LegacyEntityReloader implements EntityReloader
{
    /**
     * Reads the entity again from the store, or hands back the value as it is when it is not an entity, has no id, or the record is gone or of another class.
     */
    public function reload(object $value): object
    {
        if (!$value instanceof Entity) {
            return $value;
        }
        $id = $value->getID();
        if (!is_string($id) || $id === '') {
            return $value;
        }
        $db = Idno::site()->db();
        $ignore = $db->setIgnoreAccess(true);
        try {
            $fresh = Entity::getByID($id);
        } finally {
            $db->setIgnoreAccess($ignore);
        }

        return $fresh instanceof Entity && $fresh::class === $value::class ? $fresh : $value;
    }
}
