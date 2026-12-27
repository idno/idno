<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Core\EventQueue;
use Idno\Entities\User;
use Idno\Http\Page\LogText;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Main;
use IdnoPlugins\Atmosphere\XrpcException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * Taking a record away from a member's account, and trying again when that fails.
 *
 * A post that is deleted, made private, taken down or hidden by a ban must come off the member's PDS and Bluesky. When the PDS does not answer, the
 * record is not forgotten: its collection and key (nothing of its content) go on a short list kept on the member, and are tried again at the member's
 * next write, and by a queued job after a pause that grows (five minutes, then four times longer each time). The PDS answering that the record is not
 * there ends the entry. An entry that has failed six times, or is a month old, is given up: the member's settings page then says the last attempt
 * failed, as it does for any write.
 */
#[Autoconfigure(public: true)]
final class PendingRemovals
{
    /** How many removals a member may have waiting: the oldest are given up beyond this */
    public const MAX_ENTRIES = 100;

    /** How many times a removal is tried again before it is given up */
    public const MAX_RETRIES = 6;

    /** How long a removal is tried again for, in seconds */
    public const MAX_AGE = 30 * 86400;

    /** The first pause, in seconds; each later one is four times as long */
    public const FIRST_PAUSE = 300;

    /** The event the queue runs to try a member's removals again */
    public const RETRY_EVENT = 'atmosphere/removals';

    /** @var list<array{did: string, collection: string, rkey: string, entity: string}> removals that failed in this call and are to be kept */
    private array $failed = [];

    /** The id of the post the take-away in progress is for ('' when it is not for one post) */
    private string $entityId = '';

    private ?\Throwable $firstFailure = null;

    /**
     * Builds the service from the logger and the queue that runs the retries.
     *
     * @param LoggerInterface $logger the site's logger
     * @param EventQueue $queue the queue the later retry is scheduled on
     */
    public function __construct(private readonly LoggerInterface $logger, private readonly EventQueue $queue)
    {
    }

    /**
     * Starts a take-away: whatever an earlier one that never reached settle() left is forgotten.
     */
    public function begin(string $entityId = ''): void
    {
        $this->failed = [];
        $this->firstFailure = null;
        $this->entityId = $entityId;
    }

    /**
     * Takes one record away. A record the PDS says is not there is gone all the same. A failure is kept for settle(), and never thrown, so the rest of
     * the take-away goes on and the post forgets the record the list now holds.
     */
    public function delete(ATProtoClient $client, string $collection, string $rkey): void
    {
        try {
            $client->deleteRecord($collection, $rkey);
        } catch (\Throwable $e) {
            if (self::isGone($e)) {
                return;
            }
            $this->failed[] = ['did' => $client->getDid(), 'collection' => $collection, 'rkey' => $rkey, 'entity' => $this->entityId];
            $this->firstFailure ??= $e;
        }
    }

    /**
     * Ends a take-away: what failed is put on the member's list (with the failure noted for their settings page), or, when nothing failed, the session
     * is kept as after any write.
     */
    public function settle(User $user, ?ATProtoClient $client): void
    {
        if ($this->failed === []) {
            Main::saveAfterSuccess($user, $client);

            return;
        }
        $failed = $this->failed;
        $failure = $this->firstFailure;
        $this->failed = [];
        $this->firstFailure = null;
        $this->logger->error('Atmosphere: ' . count($failed) . ' record(s) could not be removed and are kept to try again: ' . LogText::clean($failure?->getMessage() ?? ''));
        $now = time();
        Main::keepSession($user, $client, Main::describeFailure($failure ?? new \RuntimeException('')) + ['at' => $now], static function (User $fresh) use ($failed, $now): void {
            $list = self::listOf($fresh);
            foreach ($failed as $entry) {
                $list[] = $entry + ['tries' => 0, 'at' => $now, 'after' => $now + self::FIRST_PAUSE];
            }
            $fresh->standardsitesync_pending_removals = self::bounded($list);
        });
        $this->scheduleRetry($user, self::FIRST_PAUSE);
    }

    /**
     * Tries the removals the member has waiting. Called with a client the caller already made, at the member's next write, by the queued retry, and
     * when they disconnect (`$all`: whether or not their pause is over).
     *
     * @param \Closure(string): ?bool $isLive Told the id of the post an entry was kept for: true when that post is public and published again, whose
     *                                     record was written again since, so the entry is dropped and the record is not deleted; null when it
     *                                     cannot be told (the post's content type did not answer), and the entry is kept as it is, not tried
     *
     * @return int how many removals are still waiting
     */
    public function drain(User $user, ATProtoClient $client, bool $all = false, ?\Closure $isLive = null): int
    {
        $waiting = self::listOf($user);
        if ($waiting === []) {
            return 0;
        }
        $now = time();
        $did = $client->getDid();
        $done = [];
        $tried = [];
        $gaveUp = false;
        foreach ($waiting as $entry) {
            $key = self::keyOf($entry);
            if ($entry['did'] !== $did || $now - $entry['at'] > self::MAX_AGE) {
                // (another account's, or too old: nothing this connection can still do)
                $done[$key] = true;
                $gaveUp = $gaveUp || $entry['did'] === $did;
                continue;
            }
            $live = $entry['entity'] !== '' && $isLive !== null ? $isLive($entry['entity']) : false;
            if ($live === null) {
                // (nothing can be told of the post just now: the entry waits, as it was)
                continue;
            }
            if ($live) {
                // (the post is public and published again: what is on the account is its record, not one to take away)
                $done[$key] = true;
                continue;
            }
            if (!$all && $entry['after'] > $now) {
                continue;
            }
            try {
                $client->deleteRecord($entry['collection'], $entry['rkey']);
                $done[$key] = true;
            } catch (\Throwable $e) {
                if (self::isGone($e)) {
                    $done[$key] = true;
                    continue;
                }
                if ($entry['tries'] + 1 >= self::MAX_RETRIES) {
                    $done[$key] = true;
                    $gaveUp = true;
                    $this->logger->error('Atmosphere: a record could not be removed, and is given up: ' . LogText::clean($e->getMessage()));
                    continue;
                }
                $tried[$key] = $entry['tries'] + 1;
            }
        }
        $failure = $gaveUp ? ['kind' => 'failed', 'detail' => '', 'at' => $now] : null;
        $remaining = 0;
        $next = self::MAX_AGE;
        Main::keepSession($user, $client, $failure, static function (User $fresh) use ($done, $tried, $now, &$remaining, &$next): void {
            $list = [];
            foreach (self::listOf($fresh) as $entry) {
                $key = self::keyOf($entry);
                if (isset($done[$key])) {
                    continue;
                }
                if (isset($tried[$key])) {
                    $entry['tries'] = $tried[$key];
                    $entry['after'] = $now + self::pause($entry['tries']);
                }
                $list[] = $entry;
                $next = min($next, max(0, $entry['after'] - $now));
            }
            $remaining = count($list);
            $fresh->standardsitesync_pending_removals = $list === [] ? null : $list;
        });
        if ($remaining > 0) {
            $this->scheduleRetry($user, $next);
        }

        return $remaining;
    }

    /**
     * The queued retry: the member's waiting removals are tried again, if they are still connected.
     */
    public function retryFor(string $memberId, ?\Closure $isLive = null): void
    {
        // A removal only takes content away: it is tried for a member who is banned (what a ban hid must come off their account, and they can write
        // nothing that would try it) and for one whose account is being deleted, for as long as their connection is stored
        $member = Main::storedMemberById($memberId);
        if ($member === null || !Main::isUserConnected($member)) {
            return;
        }
        try {
            $this->drain($member, new ATProtoClient(Main::getATProtoSessionForUser($member)), false, $isLive);
        } catch (\Throwable $e) {
            $this->logger->error('Atmosphere: removals could not be tried again: ' . LogText::clean($e->getMessage()));
        }
    }

    /**
     * How many removals a member has waiting.
     */
    public static function count(User $user): int
    {
        return count(self::listOf($user));
    }

    /**
     * Queues a retry of the member's removals after the pause, which is never less than a minute.
     */
    private function scheduleRetry(User $user, int $seconds): void
    {
        // (where events run at once there is no later: the next write of the member tries again)
        $this->queue->enqueueLater(self::RETRY_EVENT, ['member_id' => (string) $user->getID()], max(60, $seconds));
    }

    /** The pause before the next try, after `$tries` failures of it: five minutes, then four times as long each time */
    private static function pause(int $tries): int
    {
        return self::FIRST_PAUSE * (4 ** max(0, $tries));
    }

    /**
     * Whether the failure is the PDS saying the record is not there.
     */
    private static function isGone(\Throwable $e): bool
    {
        return $e instanceof XrpcException && ($e->getErrorName() === 'RecordNotFound' || $e->getStatus() === 404);
    }

    /**
     * The key that makes an entry the same removal as another: the account, the collection and the record key.
     *
     * @param array{did: string, collection: string, rkey: string} $entry the removal's entry
     */
    private static function keyOf(array $entry): string
    {
        return $entry['did'] . '|' . $entry['collection'] . '|' . $entry['rkey'];
    }

    /**
     * What the member has stored, cut to what the entries are (anything else in the field is dropped).
     *
     * @return list<array{did: string, collection: string, rkey: string, entity: string, tries: int, at: int, after: int}> the waiting removals, one for each record
     */
    private static function listOf(User $user): array
    {
        $stored = $user->standardsitesync_pending_removals;
        if (!is_array($stored)) {
            return [];
        }
        $list = [];
        foreach ($stored as $entry) {
            if (!is_array($entry) || !is_string($entry['did'] ?? null) || !is_string($entry['collection'] ?? null) || !is_string($entry['rkey'] ?? null)) {
                continue;
            }
            $list[self::keyOf($entry)] = [
                'did'        => $entry['did'],
                'collection' => $entry['collection'],
                'rkey'       => $entry['rkey'],
                'entity'     => is_string($entry['entity'] ?? null) ? $entry['entity'] : '',
                'tries'      => (int) ($entry['tries'] ?? 0),
                'at'         => (int) ($entry['at'] ?? 0),
                'after'      => (int) ($entry['after'] ?? 0),
            ];
        }

        return array_values($list);
    }

    /**
     * Keeps one entry for each record and no more than MAX_ENTRIES of them, dropping the oldest.
     *
     * @param list<array{did: string, collection: string, rkey: string, entity?: string, tries?: int, at?: int, after?: int}> $list the entries, oldest first
     * @return list<array<string, mixed>> the newest entries, one for each record
     */
    private static function bounded(array $list): array
    {
        $unique = [];
        foreach ($list as $entry) {
            $unique[self::keyOf($entry)] = $entry;
        }

        return array_slice(array_values($unique), -self::MAX_ENTRIES);
    }
}
