<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Idno\Config\BootConfig;
use Idno\Console\QueueWorkCommand;
use Idno\Legacy\MessengerEventQueue;
use Idno\Queue\AbandonedMessages;
use Idno\Queue\LegacyQueueDrain;
use Idno\Queue\QueuedEvent;
use Idno\Queue\ResilientTransport;
use Idno\Storage\RecordStore;
use Idno\Storage\AttributeTypeMap;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Tests\Storage\PrivateDatabase;
use Tests\Unit\Queue\CollectingLogger;
use Tests\Unit\Queue\ScriptedTransport;

/**
 * `service-event-queue` in-process, on an in-memory SQLite database and doubles: a stop request
 * (SIGTERM, SIGINT) is never lost, `--once` does not end while the database is busy, and the memory
 * limit the worker stops itself at.
 */
final class QueueWorkCommandTest extends TestCase
{
    private Connection $connection;

    private int $transportFetched = 0;

    private ?QueueWorkCommand $command = null;

    private int $handled = 0;

    private ?CollectingLogger $log = null;

    private bool $deleteFails = false;

    /** @var array<string, mixed> */
    private array $boot = ['url' => 'https://example.com/'];

    private string $queueSetting = 'AsynchronousQueue';

    /** @var \Closure(): int what the worker is told its process uses: never the real figure, which grows with a suite's tests */
    private \Closure $memoryUsage;

    /** @var list<string> */
    private array $drainSends = [];

    /** Opens an in-memory database and has the worker's memory reading say zero. */
    protected function setUp(): void
    {
        $this->connection = PrivateDatabase::sqliteMemory();
        $this->memoryUsage = static fn (): int => 0;
    }

    /** Stores a queued event of the old kind (number n) in the database, complete or not. */
    private function legacyRecord(int $n, bool $complete = false): void
    {
        $id = sprintf('00000000-0000-4000-8000-%012d', $n);
        $this->assertNotFalse(PrivateDatabase::recordStore($this->connection, null, new AttributeTypeMap())->save('entities', [
            '_id' => $id, 'uuid' => 'http://example.test/view/' . $id, 'entity_subtype' => LegacyQueueDrain::RECORD_CLASS, 'owner' => '',
            'created' => $n, 'queue' => 'default', 'event' => 'post/note/n' . $n, 'eventData' => serialize(['n' => $n]),
            'runAsContext' => false, 'complete' => $complete, 'queuedTs' => $n, 'access' => 'PUBLIC',
        ]));
    }

    /** The number of records the database stores. */
    private function pending(): int
    {
        return (int) $this->connection->fetchOne('select count(*) from idno_entities');
    }

    /**
     * Builds the worker command over the test's database, with a bus that records what it moves and a queue of the old kind.
     *
     * @param \Closure(): TransportInterface $transport Makes the transport the worker reads from.
     * @param bool $signalOnFirstSend Whether to tell the worker to stop as soon as the first record has been moved.
     * @param float $busyGiveUp Seconds the worker may wait on a busy queue before giving up.
     */
    private function command(\Closure $transport, bool $signalOnFirstSend = false, float $busyGiveUp = 30.0): QueueWorkCommand
    {
        $drainBus = new class($this, $signalOnFirstSend) implements MessageBusInterface {
            /** Keeps the test to report to and whether to stop the worker at the first record moved. */
            public function __construct(private readonly QueueWorkCommandTest $test, private readonly bool $signal)
            {
            }

            /** Reports the event moved to the test instead of queueing it. */
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->test->sent($message->event, $this->signal);

                return new Envelope($message);
            }
        };
        $store = PrivateDatabase::recordStore($this->connection, null, new AttributeTypeMap());
        if ($this->deleteFails) {
            $store = new class($store) implements RecordStore {
                /** Wraps the real store. */
                public function __construct(private readonly RecordStore $inner)
                {
                }

                /** Passes the call to the real store. */
                public function save(string $collection, array $record): string|false
                {
                    return $this->inner->save($collection, $record);
                }

                /** Passes the call to the real store. */
                public function findById(string $collection, string $id): ?array
                {
                    return $this->inner->findById($collection, $id);
                }

                /** Passes the call to the real store. */
                public function findByUuid(string $collection, string $uuid): ?array
                {
                    return $this->inner->findByUuid($collection, $uuid);
                }

                /** Passes the call to the real store. */
                public function findLatest(string $collection): ?array
                {
                    return $this->inner->findLatest($collection);
                }

                /** Passes the call to the real store. */
                public function find(string $collection, \Idno\Storage\Criteria $criteria, int $limit, int $offset): array
                {
                    return $this->inner->find($collection, $criteria, $limit, $offset);
                }

                /** Passes the call to the real store. */
                public function count(string $collection, \Idno\Storage\Criteria $criteria): int
                {
                    return $this->inner->count($collection, $criteria);
                }

                /** Fails every delete, with a message that names a secret detail. */
                public function delete(string $collection, string $id): bool
                {
                    throw new \RuntimeException('the database refused: secret-detail');
                }

                /** Passes the call to the real store. */
                public function claim(string $collection, string $id): bool
                {
                    return $this->inner->claim($collection, $id);
                }

                /** Passes the call to the real store. */
                public function deleteAll(string $collection): bool
                {
                    return $this->inner->deleteAll($collection);
                }
            };
        }
        $drain = new LegacyQueueDrain($this->connection, $store, $drainBus, new NullLogger());
        $this->log = new CollectingLogger();
        $kernel = $this->createMock(KernelInterface::class);

        return $this->command = new QueueWorkCommand(
            fn (): MessengerEventQueue => new MessengerEventQueue(static fn (): MessageBusInterface => new MessageBus([]), fn (): string => $this->queueSetting, static fn (): ?string => null, static fn (): mixed => null, new NullLogger()),
            static fn (): LegacyQueueDrain => $drain,
            fn (): AbandonedMessages => new AbandonedMessages($this->connection),
            function () use ($transport): TransportInterface {
                ++$this->transportFetched;

                return $transport();
            },
            fn (): MessageBusInterface => new MessageBus([new HandleMessageMiddleware(new HandlersLocator([QueuedEvent::class => [function (): void {
                ++$this->handled;
            }]]))]),
            fn (): CollectingLogger => $this->log,
            new EventDispatcher(),
            $kernel,
            new BootConfig($this->boot, false),
            $busyGiveUp,
            $this->memoryUsage,
        );
    }

    /**
     * Records that the bus moved this event, and stops the worker when told to after the first one.
     *
     * @internal for the bus above
     */
    public function sent(string $event, bool $signal): void
    {
        $this->drainSends[] = $event;
        if ($signal && count($this->drainSends) === 1) {
            $this->command?->handleSignal(\SIGTERM);
        }
    }

    public function testAStopRequestedBeforeTheWorkerExistsIsNotLost(): void
    {
        $this->legacyRecord(1);
        $command = $this->command(static fn (): TransportInterface => new ScriptedTransport([]));
        $command->handleSignal(\SIGTERM);

        $tester = new CommandTester($command);
        $exit = $tester->execute(['--once' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(0, $this->transportFetched, 'it did not start consuming');
        $this->assertSame([], $this->drainSends, 'it did not even drain');
        $this->assertSame(1, $this->pending());
        $this->assertStringContainsString('Stopped', $tester->getDisplay());
    }

    public function testAStopArrivingWhileItDrainsEndsTheDrainBetweenRecordsAndDoesNotConsume(): void
    {
        foreach ([1, 2, 3] as $n) {
            $this->legacyRecord($n);
        }
        $command = $this->command(static fn (): TransportInterface => new ScriptedTransport([]), signalOnFirstSend: true);

        $tester = new CommandTester($command);
        $exit = $tester->execute(['--once' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(['post/note/n1'], $this->drainSends, 'the record in hand was moved whole, the others not started');
        $this->assertSame(2, $this->pending(), 'the rest are still pending');
        $this->assertSame(0, $this->transportFetched, 'and nothing was consumed');
        $this->assertStringContainsString('Stopped', $tester->getDisplay());
    }

    public function testAStopRequestedWhileTheWorkerIsBeingBuiltEndsTheRunBeforeAnyMessageIsRead(): void
    {
        $reads = 0;
        $command = $this->command(function () use (&$reads): TransportInterface {
            // The signal arrives after the last check and before the worker exists.
            $this->command?->handleSignal(\SIGTERM);

            return new class($reads) implements TransportInterface {
                /** Counts the reads the transport is asked for. */
                public function __construct(private int &$reads)
                {
                }

                /** Counts the read and returns a message to handle. */
                public function get(): iterable
                {
                    ++$this->reads;

                    return [new Envelope(new QueuedEvent('idno', 'e', [], null))];
                }

                /** Does nothing: nothing is kept to acknowledge. */
                public function ack(Envelope $envelope): void
                {
                }

                /** Does nothing: nothing is kept to reject. */
                public function reject(Envelope $envelope): void
                {
                }

                /** Returns the envelope as given. */
                public function send(Envelope $envelope): Envelope
                {
                    return $envelope;
                }
            };
        });

        $exit = (new CommandTester($command))->execute(['--once' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $this->transportFetched, 'the worker was being built');
        $this->assertSame(0, $reads, 'but it read nothing');
        $this->assertSame(0, $this->handled);
    }

    public function testHousekeepingThatFailsNeverKeepsTheWorkerFromConsuming(): void
    {
        $this->deleteFails = true;
        $this->legacyRecord(1, complete: true);
        $command = $this->command(static fn (): TransportInterface => new ScriptedTransport([[new Envelope(new QueuedEvent('idno', 'waiting', [], null))]]));

        $exit = (new CommandTester($command))->execute(['--once' => true]);

        $this->assertSame(0, $exit);
        $this->assertSame(1, $this->handled, 'the waiting message was handled');
        $warnings = array_values(array_filter($this->log->lines, static fn (array $line): bool => $line[0] === 'warning'));
        $this->assertCount(1, $warnings, 'one warning line (the worker logs its own lines at other levels)');
        $this->assertStringContainsString(\RuntimeException::class, $warnings[0][1]);
        $this->assertStringNotContainsString('secret-detail', $warnings[0][1], 'the exception\'s class only');
    }

    /**
     * @return array<string, array{array<string, mixed>}> Boot configurations with no absolute `url`, each named for what is wrong.
     */
    public static function bootConfigurationsWithoutAUsableUrl(): array
    {
        return [
            'no url' => [[]],
            'a url with no scheme' => [['url' => 'example.com/']],
            'a relative url' => [['url' => '/']],
        ];
    }

    /**
     * Checks that the worker will not start, and neither drains nor consumes, without an absolute url in its boot configuration.
     *
     * @dataProvider bootConfigurationsWithoutAUsableUrl
     *
     * @param array<string, mixed> $boot The boot configuration to run the worker with.
     */
    public function testItRefusesToStartWithoutAnExplicitAbsoluteUrlBeforeDrainingOrConsuming(array $boot): void
    {
        $this->boot = $boot;
        $this->legacyRecord(1);
        $tester = new CommandTester($this->command(static fn (): TransportInterface => new ScriptedTransport([[new Envelope(new QueuedEvent('idno', 'waiting', [], null))]])));

        $exit = $tester->execute(['--once' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('url = "https://example.com/"', $tester->getErrorOutput());
        $this->assertStringContainsString('IDNO_URL=https://example.com/', $tester->getErrorOutput());
        $this->assertSame([], $this->drainSends, 'nothing was drained');
        $this->assertSame(0, $this->transportFetched, 'nothing was consumed');
        $this->assertSame(1, $this->pending());
        $this->assertStringNotContainsString('Processing', $tester->getDisplay());
    }

    public function testASiteWithoutTheAsynchronousQueueNeverNeedsAUrlAndIsRefusedForTheQueueAsBefore(): void
    {
        $this->boot = [];
        $this->queueSetting = 'SynchronousQueue';
        $tester = new CommandTester($this->command(static fn (): TransportInterface => new ScriptedTransport([])));

        $exit = $tester->execute(['--once' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('The event queue is not set to AsynchronousQueue', $tester->getDisplay());
        $this->assertStringNotContainsString('IDNO_URL', $tester->getDisplay());
    }

    /**
     * A transport that is always empty and that throws when read more than $limit times, so that a
     * daemon that does not stop fails the test instead of hanging it.
     */
    private function emptyButNotForEver(int $limit, ?\Closure $onRead = null): \Closure
    {
        return static function () use ($limit, $onRead): TransportInterface {
            return new class($limit, $onRead) implements TransportInterface {
                private int $reads = 0;

                /** Sets how many reads are allowed and what to call at each. */
                public function __construct(private readonly int $limit, private readonly ?\Closure $onRead)
                {
                }

                /** Returns no messages; fails the test when read more often than allowed. */
                public function get(): iterable
                {
                    if (++$this->reads > $this->limit) {
                        throw new \LogicException('the worker did not stop');
                    }
                    if ($this->onRead !== null) {
                        ($this->onRead)($this->reads);
                    }

                    return [];
                }

                /** Does nothing: nothing is kept to acknowledge. */
                public function ack(Envelope $envelope): void
                {
                }

                /** Does nothing: nothing is kept to reject. */
                public function reject(Envelope $envelope): void
                {
                }

                /** Returns the envelope as given. */
                public function send(Envelope $envelope): Envelope
                {
                    return $envelope;
                }
            };
        };
    }

    public function testTheDaemonStopsItselfAfterItsTimeLimitBetweenMessages(): void
    {
        $tester = new CommandTester($this->command($this->emptyButNotForEver(10)));
        $started = microtime(true);

        $exit = $tester->execute(['--time-limit' => '1', '--interval' => '1']);

        $this->assertSame(0, $exit);
        $this->assertLessThan(6, microtime(true) - $started);
        $this->assertGreaterThan(0.5, microtime(true) - $started, 'not at once: after the limit');
    }

    public function testTheDaemonStopsWhenItsProcessUsesTooMuchMemoryAndSaysSo(): void
    {
        $this->memoryUsage = static fn (): int => QueueWorkCommand::MEMORY_LIMIT_BYTES + 1;
        $tester = new CommandTester($this->command($this->emptyButNotForEver(10)));

        $exit = $tester->execute(['--time-limit' => '0', '--interval' => '1']);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('used a lot of memory', $tester->getDisplay());
    }

    public function testTheTimeLimitIsOneHourByDefaultAndZeroMeansNone(): void
    {
        $definition = $this->command(static fn (): TransportInterface => new ScriptedTransport([]))->getDefinition();

        $this->assertSame('3600', (string) $definition->getOption('time-limit')->getDefault());
        $this->assertSame(0, QueueWorkCommand::timeLimitSeconds('0'));
        $this->assertSame(0, QueueWorkCommand::timeLimitSeconds('-5'));
        $this->assertSame(3600, QueueWorkCommand::timeLimitSeconds('3600'));
        $this->assertSame(3600, QueueWorkCommand::timeLimitSeconds('soon'), 'an unreadable limit is the default');
    }

    public function testOnceIgnoresTheTimeLimit(): void
    {
        $tester = new CommandTester($this->command(static fn (): TransportInterface => new ScriptedTransport([])));

        $this->assertSame(0, $tester->execute(['--once' => true, '--time-limit' => '1']));
    }

    public function testWithoutAStopItDrainsAndConsumesAndEndsOnAnEmptyQueue(): void
    {
        $this->legacyRecord(1);
        $tester = new CommandTester($this->command(static fn (): TransportInterface => new ScriptedTransport([])));

        $this->assertSame(0, $tester->execute(['--once' => true]));
        $this->assertSame(1, $this->transportFetched);
        $this->assertSame(0, $this->pending());
    }

    public function testOnceGivesUpWhenTheDatabaseStaysBusySayingSoOnStderr(): void
    {
        $driver = new class('database is locked') extends AbstractException {
        };
        $busy = new TransportException('locked', 0, new LockWaitTimeoutException($driver, null));
        $transport = fn (): TransportInterface => new ResilientTransport(new ScriptedTransport(array_fill(0, 50, $busy)), $this->connection, new CollectingLogger());
        $tester = new CommandTester($this->command($transport, busyGiveUp: 0.0));

        $exit = $tester->execute(['--once' => true], ['capture_stderr_separately' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('busy', $tester->getErrorOutput());
        $this->assertStringContainsString('may be waiting', $tester->getErrorOutput());
    }

    /**
     * @return array<string, array{string|false, int}> Each `memory_limit` setting (false for none) and the limit in bytes the worker should take from it.
     */
    public static function memoryLimits(): array
    {
        $ceiling = QueueWorkCommand::MEMORY_LIMIT_BYTES;

        return [
            'unlimited' => ['-1', $ceiling],
            'zero' => ['0', $ceiling],
            'unset' => [false, $ceiling],
            'empty' => ['', $ceiling],
            '128M is 80%' => ['128M', (int) (128 * 1048576 * 0.8)],
            'in bytes' => ['100000000', 80000000],
            '1G is above the ceiling at 80%' => ['1G', $ceiling],
            '320M: 80% is the ceiling' => ['320M', $ceiling],
            '256k' => ['256k', (int) (256 * 1024 * 0.8)],
            'unreadable' => ['lots', $ceiling],
        ];
    }

    /**
     * Checks the worker's memory limit against PHP's setting.
     *
     * @dataProvider memoryLimits
     */
    public function testTheMemoryLimitFollowsPhpsAndNeverExceedsTheCeiling(string|false $ini, int $expected): void
    {
        $this->assertSame($expected, QueueWorkCommand::memoryLimitBytes($ini));
    }
}
