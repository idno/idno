<?php

declare(strict_types=1);

namespace Idno\Storage\Criterion;

/**
 * field is less than value. The value is exactly what the caller passed (a bool stays a bool, an int an int).
 */
final class LessThan implements Criterion
{
    /** Makes the condition that the field's value is less than the value. */
    public function __construct(
        public readonly string $field,
        public readonly string|int|float|bool|null $value,
    )
    {
    }
}
