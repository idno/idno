<?php

declare(strict_types=1);

namespace Idno\Storage\Criterion;

/**
 * field equals value. The value is exactly what the caller passed (a bool stays a bool, an int an int).
 */
final class Equals implements Criterion
{
    /**
     * Holds the condition.
     *
     * @param string $field the stored field the condition tests
     * @param string|int|float|bool|null $value the value the field must equal, compared as given (a bool is not turned into an int)
     */
    public function __construct(
        public readonly string $field,
        public readonly string|int|float|bool|null $value,
    )
    {
    }
}
