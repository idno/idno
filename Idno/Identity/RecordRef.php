<?php

declare(strict_types=1);

namespace Idno\Identity;

/**
 * Where a stored record is: its collection, its `_id` and the class it is an instance of (`entity_subtype`). A value object, not a service.
 */
final class RecordRef
{
    /**
     * Names a record by where it is stored. `class` is empty when the record has no `entity_subtype`.
     */
    public function __construct(public readonly string $collection, public readonly string $id, public readonly string $class)
    {
    }
}
