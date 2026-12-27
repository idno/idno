<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\EventQueue;
use Idno\Queue\QueuedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;

/**
 * `Idno::site()->queue()`: the legacy EventQueue API over Symfony Messenger.
 *
 * When the site's `event_queue` setting is `AsynchronousQueue` (or `Idno\Core\AsynchronousQueue`: the
 * class of that name is gone, but the value stays the way a site turns the queue on) enqueue() sends
 * a QueuedEvent on the bus, which routes it to the `idno` transport; the worker (`service-event-queue`)
 * triggers the event later, as the user it was queued for. In any other
 * case the event runs at once, in the caller's request, as the synchronous queue always did, and its
 * result is kept for the request.
 *
 * It lives in Idno\Legacy because it IS the legacy API: it is built by LegacyServiceFactory from
 * closures that read the legacy configuration, session, event dispatcher and logger when they are
 * needed (the queue is built before the session and the logger exist).
 */
final class MessengerEventQueue extends EventQueue
{
    /** The values of the `event_queue` setting that turn the asynchronous queue on, with or without the old class name's namespace. */
    private const ASYNCHRONOUS = '/^\\\\?(?:Idno\\\\Core\\\\)?AsynchronousQueue$/i';

    /** The values that mean "run at once": no setting, and the name of the class that did. */
    private const SYNCHRONOUS = '/^\\\\?(?:Idno\\\\Core\\\\)?SynchronousQueue$/i';

    /** @var array<string, mixed> results of events run at once, by id */
    private array $results = [];

    private bool $warned = false;

    /**
     * @param \Closure(): MessageBusInterface         $bus        the message bus, fetched when the first event is sent (building it needs the transport)
     * @param \Closure(): ?string                     $setting    the `event_queue` setting, read at each call
     * @param \Closure(): ?string                     $currentUser the uuid of the logged-in user, null when nobody is
     * @param \Closure(string, array<mixed>): mixed   $trigger    triggers an event as any code does
     * @param LoggerInterface                     $logger     Where the queue writes its warnings and errors
     */
    public function __construct(
        private readonly \Closure $bus,
        private readonly \Closure $setting,
        private readonly \Closure $currentUser,
        private readonly \Closure $trigger,
        private readonly LoggerInterface $logger,
    )
    {
        parent::__construct();
    }

    /**
     * Whether events are queued for a worker (true) or run at once (false). A site whose `event_queue`
     * names any other class gets false and one warning in the log: the classes a plugin could supply
     * for it are no longer used.
     *
     * @return bool True when events are queued for a worker, false when they run at once
     */
    public function isAsynchronous(): bool
    {
        $setting = ($this->setting)();
        if (!is_string($setting) || trim($setting) === '') {
            return false;
        }
        if (preg_match(self::ASYNCHRONOUS, $setting) === 1) {
            return true;
        }
        if (preg_match(self::SYNCHRONOUS, $setting) !== 1 && !$this->warned) {
            $this->warned = true;
            $this->logger->warning('event_queue is set to ' . self::printable($setting) . ', which this version of Idno does not use: events run at once. Set event_queue = \'AsynchronousQueue\' for a queue run by a worker.');
        }

        return false;
    }

    /**
     * @param  string|null  $queueName the legacy queue name (`default` when empty), kept in the message
     * @param  string       $eventName the name of the event to trigger
     * @param  array<mixed> $eventData the data the event's listeners are given
     * @param  string|null|false $runAsUser the record id of the user the event runs as; the logged-in user's when empty; false for nobody, whoever is logged in
     * @return string|false an id (the transport's id of the message, or for an event run at once an opaque string), false when the message could not be sent
     */
    public function enqueue($queueName, $eventName, array $eventData, $runAsUser = null)
    {
        if (!$this->isAsynchronous()) {
            return $this->runAtOnce((string) $eventName, $eventData);
        }

        return $this->send($queueName, $eventName, $eventData, $runAsUser, []);
    }

    /**
     * Queues the event so that it waits `$delaySeconds` before a worker takes it. Where events run at once nothing is queued and the answer is false.
     *
     * @param string $eventName The name of the event to trigger
     * @param array<mixed> $eventData The data the event's listeners are given
     * @param int|float|string $delaySeconds How many seconds the event waits before a worker takes it (a negative number counts as 0)
     * @param string|null|false $runAsUser The record id of the user the event runs as; false (the default) for nobody, whoever is logged in; null or empty for the logged-in user
     * @return string|false The transport's id of the message, or false when events run at once or the message could not be sent
     */
    public function enqueueLater($eventName, array $eventData, $delaySeconds, $runAsUser = false)
    {
        if (!$this->isAsynchronous()) {
            return false;
        }

        return $this->send('default', $eventName, $eventData, $runAsUser, [new DelayStamp(max(0, (int) $delaySeconds) * 1000)]);
    }

    /**
     * @param string|null $queueName The legacy queue name (`default` when empty), kept in the message
     * @param string $eventName The name of the event to trigger
     * @param array<mixed> $eventData The data the event's listeners are given
     * @param string|null|false $runAsUser The record id of the user the event runs as; the logged-in user's when empty; false for nobody
     * @param list<\Symfony\Component\Messenger\Stamp\StampInterface> $stamps Messenger stamps to send with the message (a delay, for one)
     * @return string|false The transport's id of the message (`queued` when it gives none), or false when the message could not be sent
     */
    private function send($queueName, $eventName, array $eventData, $runAsUser, array $stamps)
    {
        $queueName = empty($queueName) ? 'default' : (string) $queueName;
        $user = $runAsUser === false ? null : ($runAsUser ?: ($this->currentUser)());
        $message = new QueuedEvent($queueName, (string) $eventName, $eventData, $user ? (string) $user : null);
        try {
            $envelope = ($this->bus)()->dispatch($message, $stamps);
        } catch (\Throwable $e) {
            // Never the event's data, and the exception's class only: its message may quote a statement.
            $this->logger->error('Failed to enqueue asynchronous event ' . self::printable((string) $eventName) . ' on queue ' . self::printable($queueName) . ': ' . $e::class);

            return false;
        }
        $this->logger->debug('Enqueued asynchronous event ' . self::printable((string) $eventName) . ' on queue ' . self::printable($queueName));
        $stamp = $envelope->last(TransportMessageIdStamp::class);

        return $stamp instanceof TransportMessageIdStamp ? (string) $stamp->getId() : 'queued';
    }

    /**
     * True for an event that ran at once (it is complete as it is enqueued); false for any other id,
     * an asynchronous event included: nothing reports on those, they are in the queue or gone.
     *
     * @param string $jobId The id enqueue() returned
     * @return bool True when the id is of an event that ran at once, false for any other id
     */
    public function isComplete($jobId)
    {
        return isset($this->results[$jobId]);
    }

    /**
     * What the listeners of an event that ran at once returned (false when one threw); null for any
     * other id, an asynchronous event included.
     *
     * @param string $jobId The id enqueue() returned
     * @return mixed What the listeners returned (false when one threw), or null when the id is not of an event that ran at once
     */
    public function getResult($jobId)
    {
        return $this->results[$jobId] ?? null;
    }

    /**
     * @param string $eventName The name of the event to trigger
     * @param array<mixed> $eventData The data the event's listeners are given
     * @return string The id the result is kept under, for isComplete() and getResult()
     */
    private function runAtOnce(string $eventName, array $eventData): string
    {
        $id = md5(microtime(true) . mt_rand() . $eventName);
        try {
            $this->results[$id] = ($this->trigger)($eventName, $eventData);
        } catch (\Exception $e) {
            $this->logger->error($e->getMessage());
            $this->results[$id] = false;
        }

        return $id;
    }

    /**
     * A value of a configuration or an event name, safe for one log line.
     *
     * @param string $value The configuration value or event name to print
     * @return string The value with control characters replaced by spaces, cut to 200 characters
     */
    private static function printable(string $value): string
    {
        return substr(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value) ?? '', 0, 200);
    }
}
