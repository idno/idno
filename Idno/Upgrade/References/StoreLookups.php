<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Idno\Storage\RecordStore;

/**
 * The answers a RecordStore gives to "which record does this value name?", kept for the length of a run (the MongoDB import's reference pass), so that a member
 * named by every post of a site is asked for once and not once per post.
 *
 * A value names a record when it is EXACTLY that record's public id (`uuid`), else exactly a record's id: the store's column may ignore capitals or accents, and
 * PHP accepts the record only when the bytes are equal. Nothing is guessed. A record's id, public id and class never change during the pass, so an answer stays
 * true; "names no record" is kept too (a reference to a record that is gone is usually repeated).
 *
 * Bounded: at most `$limit` answers (a value is at most 255 bytes, so a few MB); when it is full the lot is forgotten and refilled by what is asked next. A
 * member or a group is what most references name, and they come back at once.
 *
 * A plain helper of the import, built with new.
 */
final class StoreLookups
{
    /** The longest value a public id or record id column holds. */
    private const MAX_LENGTH = 255;

    /** The collection records are named in. */
    private const COLLECTION = 'entities';

    /** @var array<string, array{id: string, type: string}|null> */
    private array $answers = [];

    /**
     * Takes the record store to ask and how many answers to keep before the kept ones are dropped (at least 1).
     */
    public function __construct(private readonly RecordStore $store, private readonly int $limit = 5000)
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('The lookups keep at least one answer.');
        }
    }

    /**
     * The record the value names: its id and its class (`entity_subtype`, as ReferenceMap's types are), or null when it names none.
     *
     * @return array{id: string, type: string}|null The record's id and class, or null when the value names no record
     */
    public function find(string $value): ?array
    {
        if (array_key_exists($value, $this->answers)) {
            return $this->answers[$value];
        }
        if (!self::askable($value)) {
            return null;
        }
        $answer = $this->ask($value);
        if (count($this->answers) >= $this->limit) {
            $this->answers = [];
        }

        return $this->answers[$value] = $answer;
    }

    /**
     * How many answers are kept.
     */
    public function size(): int
    {
        return count($this->answers);
    }

    /**
     * Whether a record has exactly this public id.
     */
    public function hasPublicId(string $value): bool
    {
        if (!self::askable($value)) {
            return false;
        }
        $record = $this->store->findByUuid(self::COLLECTION, $value);

        return $record !== null && ($record['uuid'] ?? null) === $value;
    }

    /**
     * Asks the store which record the value names: first as a public id, then as a record id.
     *
     * @return array{id: string, type: string}|null The record's id and class, or null when none matches
     */
    private function ask(string $value): ?array
    {
        $record = $this->store->findByUuid(self::COLLECTION, $value);
        if ($record !== null && ($record['uuid'] ?? null) === $value && is_scalar($record['_id'] ?? null)) {
            return ['id' => (string) $record['_id'], 'type' => is_string($record['entity_subtype'] ?? null) ? $record['entity_subtype'] : ''];
        }
        // Exact bytes only, and a value that is the public id of one record is never taken for the id of another (the public id was tried first)
        $record = $this->store->findById(self::COLLECTION, $value);
        if ($record !== null && is_scalar($record['_id'] ?? null) && (string) $record['_id'] === $value) {
            return ['id' => $value, 'type' => is_string($record['entity_subtype'] ?? null) ? $record['entity_subtype'] : ''];
        }

        return null;
    }

    /**
     * Whether the value is worth looking up: not empty, not too long for the id columns, valid UTF-8, and not one of the words that mean access rather than a record.
     */
    private static function askable(string $value): bool
    {
        return $value !== '' && strlen($value) <= self::MAX_LENGTH && mb_check_encoding($value, 'UTF-8') && !in_array($value, ReferenceFields::ACCESS_WORDS, true);
    }
}
