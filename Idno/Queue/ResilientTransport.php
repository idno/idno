<?php

declare(strict_types=1);

namespace Idno\Queue;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\RetryableException;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * The queue's transport as a worker needs it: reading does not end the worker when the database
 * is busy or gone for a moment.
 *
 * get() asks the transport it decorates for the next message. When that fails because the database
 * is locked or busy (a lock wait timeout, a deadlock: what SQLite reports when another process
 * committed between the transport's read and its update) or the connection was lost (the database
 * restarted, the server closed an idle connection), it closes the connection when it was lost (the
 * next query opens a new one), logs ONE line at warning level and returns no message, so the worker
 * sleeps and asks again. Any other failure is thrown as it is.
 *
 * Nothing else is touched: a failure to acknowledge or reject a message is thrown (a message that
 * could not be acknowledged must be visible, not swallowed), and sending is passed through.
 */
final class ResilientTransport implements TransportInterface, KeepaliveReceiverInterface, MessageCountAwareInterface, ListableReceiverInterface
{
    private const MAX_LOGGED_BYTES = 200;

    /**
     * Wraps the transport the worker reads, with the database connection to close when it is lost and the logger for the one warning.
     */
    public function __construct(
        private readonly TransportInterface $inner,
        private readonly Connection $connection,
        private readonly LoggerInterface $logger,
    )
    {
    }

    private bool $interrupted = false;

    /**
     * Whether the last get() returned nothing only because the read was ridden out (the database
     * was busy or the connection lost), not because the queue was empty. Reset by each get().
     */
    public function lastGetWasInterrupted(): bool
    {
        return $this->interrupted;
    }

    /**
     * The next message, or none. A database that is busy or gone for a moment gives none (and one warning in the
     * log) instead of an exception, so that the worker waits and asks again; see lastGetWasInterrupted().
     *
     * @return iterable<Envelope> the next message (at most one), or nothing when the queue is empty or the read was interrupted
     */
    public function get(): iterable
    {
        $this->interrupted = false;
        try {
            return $this->inner->get(...func_get_args());
        } catch (\Throwable $e) {
            $cause = self::cause($e);
            if ($cause === null) {
                throw $e;
            }
            if ($cause instanceof ConnectionLost) {
                $this->connection->close();
            }
            $this->interrupted = true;
            $this->logger->warning('The queue could not be read, trying again: ' . self::describe($cause));

            return [];
        }
    }

    /** Passed on as it is: a failure to acknowledge a message is thrown. */
    public function ack(Envelope $envelope): void
    {
        $this->inner->ack($envelope);
    }

    /** Passed on as it is: a failure to reject a message is thrown. */
    public function reject(Envelope $envelope): void
    {
        $this->inner->reject($envelope);
    }

    /** Passed on as it is. */
    public function send(Envelope $envelope): Envelope
    {
        return $this->inner->send($envelope);
    }

    /** Passed on when the transport behind this one can keep a message alive, else nothing happens. */
    public function keepalive(Envelope $envelope, ?int $seconds = null): void
    {
        if ($this->inner instanceof KeepaliveReceiverInterface) {
            $this->inner->keepalive($envelope, $seconds);
        }
    }

    /** How many messages wait, or 0 when the transport behind this one cannot count them. */
    public function getMessageCount(): int
    {
        return $this->inner instanceof MessageCountAwareInterface ? $this->inner->getMessageCount() : 0;
    }

    /** The messages waiting, or none when the transport behind this one cannot list them. */
    public function all(?int $limit = null): iterable
    {
        return $this->inner instanceof ListableReceiverInterface ? $this->inner->all($limit) : [];
    }

    /** The message with this id, or null when there is none or the transport behind this one cannot look it up. */
    public function find(mixed $id): ?Envelope
    {
        return $this->inner instanceof ListableReceiverInterface ? $this->inner->find($id) : null;
    }

    /**
     * Whether a failure is the database being busy or gone for a moment (a lock wait timeout, a deadlock,
     * a lost connection), found in the exception or what it wraps: the one classification the queue's
     * code uses for "try again, this is not an error of ours".
     */
    public static function isInterruption(\Throwable $e): bool
    {
        return self::cause($e) !== null;
    }

    /**
     * The database failure that makes a read worth trying again (busy, locked, lost), found in the
     * exception or what it wraps; null for anything else.
     */
    private static function cause(\Throwable $e): ?\Throwable
    {
        for ($each = $e; $each !== null; $each = $each->getPrevious()) {
            if ($each instanceof RetryableException || $each instanceof ConnectionLost) {
                return $each;
            }
        }

        return null;
    }

    /**
     * The class and message of a failure on one line, with control characters replaced and cut to a bounded length, for the log.
     */
    private static function describe(\Throwable $e): string
    {
        $text = $e::class . ': ' . $e->getMessage();
        $text = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text) ?? '';

        return substr($text, 0, self::MAX_LOGGED_BYTES);
    }
}
