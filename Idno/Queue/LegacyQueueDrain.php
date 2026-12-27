<?php

declare(strict_types=1);

namespace Idno\Queue;

use Doctrine\DBAL\Connection;
use Idno\Storage\Criteria;
use Idno\Storage\JsonRecordStore;
use Idno\Storage\RecordStore;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Moves the events the previous queue stored (entities of the class Idno\Entities\AsynchronousQueuedEvent
 * that are not complete: it kept one entity per queued event) into the queue of messages, so that
 * events a site had waiting when it was upgraded are not lost. The worker runs it before it consumes.
 *
 * Each pending record, oldest first, is moved in ONE database transaction: the record is deleted
 * (the delete is the claim: a worker that finds it already gone, deleted by another worker that
 * started together with it, sends nothing) and a QueuedEvent with the same queue, event name, data
 * and user is sent; a failure of either rolls both back, so the record is never lost and never sent
 * twice. A record whose data does not unserialise, or whose send fails, is left as it is, counted in
 * `left`, and logged once with its id and event name (never its data).
 *
 * It reads the records through the RecordStore, as documents, and builds no entity itself (an entity inside an event's data is read again by the EntityReloader,
 * the adapter over the legacy application). The one statement of its own is the claim, on the
 * entities table, because RecordStore::delete() does not say whether it removed a row.
 *
 * What the previous queue stored names members and entities as 1.x did, by public id, and the upgrade turned the references of the site's records into record
 * ids: an event is moved with the same change. The member it runs as (`runAsContext`) and the member the event's data names (`user_uuid` of
 * `activitypub/deliver` becomes `user_id`; `uuid` of `account/remove` becomes `account_id`) are named by record id when a record has that exact public id, and
 * left as they were when none has: the handler then decides, as it does for a member that is closed or deleted (it drops the event, with a line of its own). An entity inside the
 * data is read again by its `_id`, so that the event sees the record as it is now.
 */
final class LegacyQueueDrain
{
    /** The class the previous queue's events were stored under (the stored `entity_subtype`). */
    public const RECORD_CLASS = 'Idno\\Entities\\AsynchronousQueuedEvent';

    private const COLLECTION = 'entities';

    private const PAGE = 200;

    /** Takes the database connection (for the claim), the record store, the message bus, the logger and, when there is one, the reader that reloads entities. */
    public function __construct(
        private readonly Connection $connection,
        private readonly RecordStore $store,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly ?EntityReloader $reloader = null,
    )
    {
    }

    /**
     * Moves every pending record of the previous queue into the queue of messages, oldest first.
     *
     * @param (\Closure(): bool)|null $shouldStop asked before each record: true ends the drain there (the
     *                                            records not yet reached stay pending; a record is never half moved)
     *
     * @return array{moved: int, left: int} How many records were moved, and how many were left where they were because they could not be moved
     */
    public function drain(?\Closure $shouldStop = null): array
    {
        $moved = 0;
        $left = 0;
        foreach ($this->pendingIds() as $id) {
            if ($shouldStop !== null && $shouldStop()) {
                break;
            }
            $record = $this->store->findById(self::COLLECTION, $id);
            if ($record === null || !$this->isPending($record)) {
                continue; // moved by another worker, or completed, since the list was made
            }
            $result = $this->move($id, $record);
            if ($result === true) {
                ++$moved;
            } elseif ($result === false) {
                ++$left;
            }
        }

        return ['moved' => $moved, 'left' => $left];
    }

    /**
     * Deletes records of the previous queue that are complete (they have no further use: nothing
     * reads them, and the old garbage collector is gone), at most $limit of them, and returns how
     * many. Pending records and every other entity are untouched.
     */
    public function removeCompleted(int $limit = 500): int
    {
        $criteria = Criteria::fromLegacyArray(['entity_subtype' => self::RECORD_CLASS, 'complete' => true]);
        $removed = 0;
        foreach ($this->store->find(self::COLLECTION, $criteria, max(0, $limit), 0) as $record) {
            if (is_string($record['_id'] ?? null) && ($record['entity_subtype'] ?? null) === self::RECORD_CLASS && !empty($record['complete']) && $this->store->delete(self::COLLECTION, $record['_id'])) {
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * The ids of the pending records, oldest queued first (then by id). Only the id and the time are
     * kept, a page at a time, so the list is small however large the data of the events.
     *
     * @return list<string> The record ids of the pending events in the order they are moved
     */
    private function pendingIds(): array
    {
        $criteria = Criteria::fromLegacyArray(['entity_subtype' => self::RECORD_CLASS, 'complete' => ['$not' => ['$in' => [true]]]]);
        $keys = [];
        for ($offset = 0;; $offset += self::PAGE) {
            $page = $this->store->find(self::COLLECTION, $criteria, self::PAGE, $offset);
            foreach ($page as $record) {
                if (is_string($record['_id'] ?? null) && $this->isPending($record)) {
                    $keys[$record['_id']] = [(int) ($record['queuedTs'] ?? 0), $record['_id']];
                }
            }
            if (count($page) < self::PAGE) {
                break;
            }
        }
        uasort($keys, static fn (array $a, array $b): int => $a <=> $b);

        return array_map('strval', array_keys($keys));
    }

    /**
     * Whether the record is an event of the previous queue that has not been completed.
     *
     * @param array<string, mixed> $record The stored document of the record
     */
    private function isPending(array $record): bool
    {
        return ($record['entity_subtype'] ?? null) === self::RECORD_CLASS && empty($record['complete']);
    }

    /**
     * Moves one pending record to the queue of messages: the record is claimed by deleting its row, and the event is dispatched in the same transaction.
     *
     * @param array<string, mixed> $record The stored document of the pending record
     *
     * @return bool|null true: moved; false: left (reported); null: another worker moved it
     */
    private function move(string $id, array $record): ?bool
    {
        $event = is_string($record['event'] ?? null) ? $record['event'] : '';
        $data = self::unserialiseData($record['eventData'] ?? null);
        if ($data === null) {
            $this->logger->error('A queued event of the previous queue could not be moved: its data cannot be read. Event ' . self::printable($id) . ' (' . self::printable($event) . ') was left where it is.');

            return false;
        }
        $queue = is_string($record['queue'] ?? null) && $record['queue'] !== '' ? $record['queue'] : 'default';
        $runAs = is_string($record['runAsContext'] ?? null) && $record['runAsContext'] !== '' ? $record['runAsContext'] : null;
        [$data, $runAs] = $this->converted($event, $data, $runAs);

        $table = JsonRecordStore::tableName(self::COLLECTION);
        try {
            $this->connection->beginTransaction();
            try {
                // The claim: whoever deletes the row moves it.
                try {
                    $claimed = (int) $this->connection->executeStatement('delete from ' . $table . ' where id = ?', [$id]);
                } catch (\Throwable $e) {
                    if (!ResilientTransport::isInterruption($e)) {
                        throw $e;
                    }
                    // Another worker holds the record's lock (it is moving it) past the busy timeout:
                    // not ours, and not a problem.
                    $this->connection->rollBack();
                    $this->logger->debug('A queued event of the previous queue is being moved by another worker: ' . self::printable($id));

                    return null;
                }
                if ($claimed === 0) {
                    $this->connection->commit();

                    return null;
                }
                $this->bus->dispatch(new QueuedEvent($queue, $event, $data, $runAs));
                $this->connection->commit();
            } catch (\Throwable $e) {
                if ($this->connection->isTransactionActive()) {
                    $this->connection->rollBack();
                }
                throw $e;
            }
        } catch (\Throwable $e) {
            $this->logger->error('A queued event of the previous queue could not be moved: ' . $e::class . '. Event ' . self::printable($id) . ' (' . self::printable($event) . ') was left where it is.');

            return false;
        }

        return true;
    }

    /**
     * The data and the member of an event with their references as record ids.
     *
     * @param array<mixed> $data The event's data as the previous queue stored it
     *
     * @return array{0: array<mixed>, 1: ?string} The data with its references as record ids, and the id of the member the event runs as (null for nobody)
     */
    private function converted(string $event, array $data, ?string $runAs): array
    {
        if ($runAs !== null) {
            // A member no record names stays as it was: the handler drops the event when the account was closed or deleted, with its own line
            $runAs = $this->recordId($runAs) ?? $runAs;
        }
        $renames = match ($event) {
            'activitypub/deliver' => ['user_uuid' => 'user_id'],
            'account/remove' => ['uuid' => 'account_id'],
            default => [],
        };
        foreach ($renames as $old => $new) {
            if (!is_string($data[$old] ?? null) || array_key_exists($new, $data)) {
                continue;
            }
            $named = $this->recordId($data[$old]);
            if ($named !== null) {
                $data[$new] = $named;
                unset($data[$old]);
            }
        }

        return [$this->reloaded($data, 0), $runAs];
    }

    /**
     * The record id of the record whose public id is exactly this value (or the value itself when it is a record id), null when none is.
     */
    private function recordId(string $value): ?string
    {
        if ($value === '' || strlen($value) > 255) {
            return null;
        }
        $found = $this->store->findByUuid(self::COLLECTION, $value);
        if (is_array($found) && ($found['uuid'] ?? null) === $value && is_string($found['_id'] ?? null) && $found['_id'] !== '') {
            return $found['_id'];
        }
        $found = str_contains($value, '/') ? null : $this->store->findById(self::COLLECTION, $value);

        return is_array($found) && ($found['_id'] ?? null) === $value ? $value : null;
    }

    /**
     * The value with every object in it (an entity the event was queued with) read again, to a bounded depth.
     */
    private function reloaded(mixed $value, int $depth): mixed
    {
        if ($this->reloader === null || $depth > 8) {
            return $value;
        }
        if (is_object($value)) {
            return $this->reloader->reload($value);
        }
        if (is_array($value)) {
            foreach ($value as $key => $each) {
                $value[$key] = $this->reloaded($each, $depth + 1);
            }
        }

        return $value;
    }

    /**
     * The data of an event as the previous queue stored it (`serialize($eventData)`), null when it
     * does not unserialise to an array.
     *
     * @return array<mixed>|null The event's data; null when it is empty, cannot be read, or holds an object of a class that no longer exists
     */
    private static function unserialiseData(mixed $text): ?array
    {
        if (!is_string($text) || $text === '') {
            return null;
        }
        $failed = false;
        set_error_handler(static function () use (&$failed): bool {
            $failed = true;

            return true;
        });
        try {
            $data = unserialize($text);
        } catch (\Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }

        return !$failed && is_array($data) && !self::holdsIncompleteClass($data) ? $data : null;
    }

    /**
     * Whether the value holds an object of a class that does not exist (an entity of a removed plugin):
     * the event could not run with it, so the record is unreadable.
     */
    private static function holdsIncompleteClass(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if ($depth > 64) {
            return true; // deeper than any event's data: not trusted
        }
        if (is_array($value)) {
            foreach ($value as $each) {
                if (self::holdsIncompleteClass($each, $depth + 1)) {
                    return true;
                }
            }
        } elseif (is_object($value)) {
            foreach ((array) $value as $each) {
                if (self::holdsIncompleteClass($each, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The value with control characters replaced by spaces, cut to 200 characters, for a log line. */
    private static function printable(string $value): string
    {
        return substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '', 0, 200);
    }
}
