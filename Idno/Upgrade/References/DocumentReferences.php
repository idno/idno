<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Idno\Identity\SiteAddresses;

/**
 * The upgrade of one stored document's references: every field ReferenceFields lists for the document's class, from the public id of the record it names to
 * that record's id. Pure: the answers come from a ReferenceMap, and nothing is read or written here.
 *
 *  - A value that names a record of the right kind is replaced by its id (under the renamed key, with the old key removed, when the field is renamed).
 *  - A value that names no record, or one of another kind, is left exactly as it was and reported (unless the field is `quiet`).
 *  - A value that is already a record id stays. An empty value, one that is not text, and the access words `PUBLIC` and `SITE` are no reference.
 *  - Converting a converted document changes nothing.
 *  - The comments a site made for its own members (`annotations`) name their author by record id when the addresses the site has had are given (AnnotationAuthors).
 */
final class DocumentReferences
{
    /**
     * Every value of the document that might be a reference, for one lookup of the whole batch.
     *
     * @param array<int|string, mixed> $document the stored document
     *
     * @return list<string> the distinct texts that might be a public id, without the access words
     */
    public static function valuesIn(array $document): array
    {
        $values = [];
        foreach (ReferenceFields::forClass($document['entity_subtype'] ?? null) as $entry) {
            $value = $document[$entry['field']] ?? null;
            if ($value === null) {
                continue;
            }
            switch ($entry['shape']) {
                case ReferenceFields::SCALAR:
                    $values[] = $value;
                    break;
                case ReferenceFields::LIST:
                    if (is_array($value)) {
                        array_push($values, ...array_values($value));
                    }
                    break;
                case ReferenceFields::LIST_OF_MAPS:
                    if (is_array($value)) {
                        foreach ($value as $item) {
                            if (is_array($item) && isset($entry['sub'], $item[$entry['sub']])) {
                                $values[] = $item[$entry['sub']];
                            }
                        }
                    }
                    break;
                case ReferenceFields::KEYS:
                case ReferenceFields::KEYS_ONLY:
                    if (is_array($value)) {
                        foreach ($value as $key => $item) {
                            if (!is_int($key)) {
                                $values[] = (string) $key;
                            } elseif ($entry['shape'] === ReferenceFields::KEYS) {
                                $values[] = $item;
                            }
                        }
                    }
                    break;
            }
            if (isset($entry['rename'], $document[$entry['rename']])) {
                $values[] = $document[$entry['rename']];
            }
        }

        return array_values(array_unique(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== '' && !in_array($value, ReferenceFields::ACCESS_WORDS, true))));
    }

    /**
     * Whether converting the document needs the members of the site (by handle and public id): it holds comments whose author is a profile address, or it is a
     * moderation case that names the reporters it mailed, or keeps a removed comment.
     *
     * @param array<int|string, mixed> $document the stored document
     */
    public static function needsMembers(array $document): bool
    {
        if (is_array($document['annotations'] ?? null) && $document['annotations'] !== []) {
            return true;
        }

        return ($document['entity_subtype'] ?? null) === ReferenceFields::CASE
            && (!empty($document['reviewed_mailed']) || is_array($document['kept_comment'] ?? null));
    }

    /**
     * Replaces each reference in the document that names a record by that record's id, and reports the ones that name none.
     *
     * @param array<int|string, mixed> $document the stored document
     */
    public static function convert(array $document, ReferenceMap $map, ?SiteAddresses $addresses = null): ConvertedDocument
    {
        $changed = false;
        $unresolved = [];
        $before = $document;
        foreach (ReferenceFields::forClass($document['entity_subtype'] ?? null) as $entry) {
            $field = $entry['field'];
            if (!array_key_exists($field, $document)) {
                continue;
            }
            $report = static function (string $value) use (&$unresolved, $entry): void {
                if (!$entry['quiet']) {
                    $unresolved[$entry['field'] . "\0" . $value] = ['field' => $entry['field'], 'value' => $value];
                }
            };
            switch ($entry['shape']) {
                case ReferenceFields::SCALAR:
                    $changed = self::scalar($document, $entry, $map, $report) || $changed;
                    break;
                case ReferenceFields::LIST:
                    $changed = self::items($document, $entry, $map, $report) || $changed;
                    break;
                case ReferenceFields::LIST_OF_MAPS:
                    $changed = self::maps($document, $entry, $map, $report) || $changed;
                    break;
                case ReferenceFields::KEYS:
                case ReferenceFields::KEYS_ONLY:
                    $changed = self::keys($document, $entry, $map, $report) || $changed;
                    break;
                case ReferenceFields::SERIALIZED_LIST:
                    unset($document[$field]);
                    $changed = true;
                    break;
            }
        }

        if (($document['entity_subtype'] ?? null) === ReferenceFields::CASE) {
            $changed = ModerationCases::rebuild($before, $document, $map, $addresses) || $changed;
        }
        if ($addresses !== null) {
            $changed = AnnotationAuthors::convert($document, $map, $addresses, $unresolved) || $changed;
        }

        return new ConvertedDocument($document, $changed, array_values($unresolved));
    }

    /**
     * Converts a field that holds one reference, moving it to the renamed key when the field is renamed.
     *
     * @param array<int|string, mixed> $document the stored document; changed in place
     * @param array{field: string, rename: ?string, kind: string, shape: string, class: ?string, except: list<string>, quiet: bool} $entry the ReferenceFields entry that says which field holds references
     * @param \Closure(string): void $report called with each value that names no record of the wanted kind
     */
    private static function scalar(array &$document, array $entry, ReferenceMap $map, \Closure $report): bool
    {
        $value = $document[$entry['field']];
        if (!self::isReference($value)) {
            return false;
        }
        $id = $map->idOf($value, $entry['kind']);
        if ($id === null) {
            $report($value);

            return false;
        }
        $rename = $entry['rename'];
        if ($rename === null) {
            if ($id === $value) {
                return false;
            }
            $document[$entry['field']] = $id;

            return true;
        }
        $existing = $document[$rename] ?? null;
        if (is_string($existing) && $existing !== '' && $existing !== $id) {
            // The record already names someone else under the new key: nothing is overwritten
            $report($value);

            return false;
        }
        $document[$rename] = $id;
        unset($document[$entry['field']]);

        return true;
    }

    /**
     * Converts a field that holds a list of references.
     *
     * @param array<int|string, mixed> $document the stored document; changed in place
     * @param array{field: string, rename: ?string, kind: string, shape: string, class: ?string, except: list<string>, quiet: bool} $entry the ReferenceFields entry that says which field holds references
     * @param \Closure(string): void $report called with each value that names no record of the wanted kind
     */
    private static function items(array &$document, array $entry, ReferenceMap $map, \Closure $report): bool
    {
        $list = $document[$entry['field']];
        if (!is_array($list)) {
            return false;
        }
        $changed = false;
        foreach ($list as $key => $value) {
            if (!self::isReference($value)) {
                continue;
            }
            $id = $map->idOf($value, $entry['kind']);
            if ($id === null) {
                $report($value);
            } elseif ($id !== $value) {
                $list[$key] = $id;
                $changed = true;
            }
        }
        $document[$entry['field']] = $list;

        return $changed;
    }

    /**
     * A list of maps (a case's notes), each naming a record under one key: that value is converted, the rest of the map stays.
     *
     * @param array<int|string, mixed> $document the stored document; changed in place
     * @param array{field: string, rename: ?string, kind: string, shape: string, class: ?string, except: list<string>, quiet: bool, sub: ?string} $entry the ReferenceFields entry; `sub` is the key of each map that holds the reference
     * @param \Closure(string): void $report called with each value that names no record of the wanted kind
     */
    private static function maps(array &$document, array $entry, ReferenceMap $map, \Closure $report): bool
    {
        $list = $document[$entry['field']];
        $sub = $entry['sub'];
        if (!is_array($list) || $sub === null) {
            return false;
        }
        $changed = false;
        foreach ($list as $key => $item) {
            if (!is_array($item) || !self::isReference($item[$sub] ?? null)) {
                continue;
            }
            $id = $map->idOf($item[$sub], $entry['kind']);
            if ($id === null) {
                $report($item[$sub]);
            } elseif ($id !== $item[$sub]) {
                $list[$key][$sub] = $id;
                $changed = true;
            }
        }
        $document[$entry['field']] = $list;

        return $changed;
    }

    /**
     * A map whose keys are the references (the people a member follows), kept in their order with what each holds. A list an earlier release wrote, of the
     * public ids as VALUES under number keys, has the values converted.
     *
     * @param array<int|string, mixed> $document the stored document; changed in place
     * @param array{field: string, rename: ?string, kind: string, shape: string, class: ?string, except: list<string>, quiet: bool} $entry the ReferenceFields entry that says which field holds references
     * @param \Closure(string): void $report called with each value that names no record of the wanted kind
     */
    private static function keys(array &$document, array $entry, ReferenceMap $map, \Closure $report): bool
    {
        $stored = $document[$entry['field']];
        if (!is_array($stored)) {
            return false;
        }
        $changed = false;
        $result = [];
        foreach ($stored as $key => $item) {
            if (is_int($key)) {
                if ($entry['shape'] === ReferenceFields::KEYS && self::isReference($item)) {
                    $id = $map->idOf($item, $entry['kind']);
                    if ($id === null) {
                        $report($item);
                    } elseif ($id !== $item) {
                        $item = $id;
                        $changed = true;
                    }
                }
                $result[$key] = $item;
                continue;
            }
            $name = (string) $key;
            $id = self::isReference($name) ? $map->idOf($name, $entry['kind']) : null;
            if ($id === null) {
                if (self::isReference($name)) {
                    $report($name);
                }
                $result[$key] = $item;
            } elseif ($id === $name) {
                $result[$key] = $item;
            } elseif (array_key_exists($id, $stored) || array_key_exists($id, $result)) {
                // Both names are in the map: neither is overwritten
                $report($name);
                $result[$key] = $item;
            } else {
                $result[$id] = $item;
                $changed = true;
            }
        }
        $document[$entry['field']] = $result;

        return $changed;
    }

    /**
     * Whether the value can name a record: a non-empty text that is not an access word.
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isReference(mixed $value): bool
    {
        return is_string($value) && $value !== '' && !in_array($value, ReferenceFields::ACCESS_WORDS, true);
    }
}
