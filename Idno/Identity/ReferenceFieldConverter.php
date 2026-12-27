<?php

declare(strict_types=1);

namespace Idno\Identity;

/**
 * The conversion of one stored field of a record, from the references it holds to record ids: one value, a list of values, or (with `$keys`) a map whose KEYS
 * are the references and whose values stay with them. Pure: what each reference names is answered by the closure it is given, and nothing is read or written here.
 *
 * - A value the closure says is already a record's id stays, and is counted (running a conversion twice changes nothing).
 * - A value that names a record of the right kind is replaced by its id; in a map, the entry keeps its place and its value.
 * - Anything else is left exactly as it was and reported with the reason: a value that names no record, one of another kind, one that is not text, a map key whose
 *   id is already a key of the same map (neither is overwritten). An empty value is no reference and is not reported.
 *
 * A value object's worth of logic, not a service: built with new.
 */
final class ReferenceFieldConverter
{
    /** The value is already the id of a record of the right kind. */
    public const ALREADY = 'already';

    /** The value names a record of the right kind. */
    public const CONVERTED = 'converted';

    /** The value names no record, or one of another kind. */
    public const LEFT = 'left';

    /**
     * Builds a converter around the function that decides what each value names.
     *
     * @param \Closure(string): array{0: string, 1: ?string, 2: string} $classify the outcome (ALREADY, CONVERTED or LEFT), the record id (for the first two) and the reason (for LEFT)
     * @param bool $keys true when the field is a map whose keys are the references (the values are left alone), false when the values are
     */
    public function __construct(private readonly \Closure $classify, private readonly bool $keys = false)
    {
    }

    /**
     * Converts the references in a field value to record ids, and reports what it did.
     *
     * @return array{value: mixed, converted: int, already: int, left: list<array{value: string, reason: string}>} the field as it should be stored, how many references were
     *                                                                                                              converted, how many were ids already, and the values left as they are
     */
    public function convert(mixed $value): array
    {
        $result = ['value' => $value, 'converted' => 0, 'already' => 0, 'left' => []];
        if ($value === null || $value === '' || $value === []) {
            return $result;
        }
        if ($this->keys) {
            if (!is_array($value)) {
                $result['left'][] = ['value' => self::describe($value), 'reason' => 'is not a map'];

                return $result;
            }
            $result['value'] = $this->convertKeys($value, $result);

            return $result;
        }
        if (is_string($value)) {
            $result['value'] = $this->one($value, $result);

            return $result;
        }
        if (!is_array($value)) {
            $result['left'][] = ['value' => self::describe($value), 'reason' => 'is not text'];

            return $result;
        }
        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $value[$key] = $this->one($item, $result);
            } elseif ($item !== null && $item !== '') {
                $result['left'][] = ['value' => self::describe($item), 'reason' => 'is not text'];
            }
        }
        $result['value'] = $value;

        return $result;
    }

    /**
     * Classifies one text value, counts the outcome in the result and returns the value to store (the record id when it was converted).
     *
     * @param array{value: mixed, converted: int, already: int, left: list<array{value: string, reason: string}>} $result the running tally, which this adds to
     */
    private function one(string $value, array &$result): string
    {
        if ($value === '') {
            return $value;
        }
        [$outcome, $id, $reason] = ($this->classify)($value);
        if ($outcome === self::CONVERTED && $id !== null) {
            ++$result['converted'];

            return $id;
        }
        if ($outcome === self::ALREADY) {
            ++$result['already'];

            return $value;
        }
        $result['left'][] = ['value' => $value, 'reason' => $reason];

        return $value;
    }

    /**
     * @param array<int|string, mixed>                                                                            $map the field's map, whose keys are the references
     * @param array{value: mixed, converted: int, already: int, left: list<array{value: string, reason: string}>} $result the running tally, which this adds to
     *
     * @return array<int|string, mixed> the map with each converted key replaced by its record id and every value kept
     */
    private function convertKeys(array $map, array &$result): array
    {
        $converted = [];
        foreach ($map as $key => $item) {
            $text = (string) $key;
            if ($text === '') {
                $converted[$key] = $item;
                continue;
            }
            [$outcome, $id, $reason] = ($this->classify)($text);
            if ($outcome === self::CONVERTED && $id !== null) {
                if (array_key_exists($id, $map) || array_key_exists($id, $converted)) {
                    // Both are in the map: neither is overwritten
                    $result['left'][] = ['value' => $text, 'reason' => 'its id is already a key of the same map'];
                    $converted[$key] = $item;
                    continue;
                }
                $converted[$id] = $item;
                ++$result['converted'];
                continue;
            }
            if ($outcome === self::ALREADY) {
                ++$result['already'];
            } else {
                $result['left'][] = ['value' => $text, 'reason' => $reason];
            }
            $converted[$key] = $item;
        }

        return $converted;
    }

    /**
     * What a value that is not text looks like in a list of what was left: its type, not its content.
     */
    private static function describe(mixed $value): string
    {
        return is_string($value) ? $value : '(' . get_debug_type($value) . ')';
    }
}
