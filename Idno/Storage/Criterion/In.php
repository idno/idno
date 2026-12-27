<?php

declare(strict_types=1);

namespace Idno\Storage\Criterion;

/**
 * field equals any of values. Values are exactly what the caller passed.
 */
final class In implements Criterion
{
    /**
     * Holds the field and the values it may equal.
     *
     * @param string $field The name of the field to match
     * @param list<string|int|float|bool|null> $values The values; a record matches when the field equals any one of them
     */
    public function __construct(
        public readonly string $field,
        public readonly array $values,
    )
    {
    }
}
