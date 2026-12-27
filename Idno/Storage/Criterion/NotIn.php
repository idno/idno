<?php

declare(strict_types=1);

namespace Idno\Storage\Criterion;

/**
 * field equals none of values. Values are exactly what the caller passed.
 */
final class NotIn implements Criterion
{
    /**
     * Takes the field and the values it must equal none of.
     *
     * @param list<string|int|float|bool|null> $values The values to exclude, compared as given
     */
    public function __construct(
        public readonly string $field,
        public readonly array $values,
    )
    {
    }
}
