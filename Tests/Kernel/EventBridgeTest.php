<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Event;
use Idno\Core\Idno;
use Idno\Core\WebSub;
use Symfony\Component\EventDispatcher\Debug\TraceableEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Tests\Fixtures\EventBridgeListener;

/**
 * Listeners the legacy application adds (`Main::registerEventHooks()`, `addListener()`) and listeners of the container (`#[AsEventListener]`)
 * hear the same legacy events, on one dispatcher, in the order of their priorities; and the legacy events never go through the tracing
 * dispatcher of debug mode. The container's listeners are Tests\Fixtures\EventBridgeListener's.
 */
final class EventBridgeTest extends \Tests\IdnoTestCase
{
    /** @var list<array{string, callable}> the legacy listeners a test added */
    private array $added = [];

    /**
     * Clears the record of what the listeners heard.
     */
    protected function setUp(): void
    {
        parent::setUp();
        EventBridgeListener::$heard = [];
    }

    /**
     * Drops the record and removes every legacy listener the test added.
     */
    protected function tearDown(): void
    {
        EventBridgeListener::$heard = null;
        foreach ($this->added as [$event, $listener]) {
            Idno::site()->events()->removeListener($event, $listener);
        }
        $this->added = [];
        parent::tearDown();
    }

    /**
     * Adds a legacy listener for an event and remembers it so it is removed after the test.
     */
    private function listen(string $event, callable $listener, int $priority = 0): void
    {
        Idno::site()->events()->addListener($event, $listener, $priority);
        $this->added[] = [$event, $listener];
    }

    /**
     * Makes a listener that records the given label when it is called.
     */
    private function hearing(string $what): \Closure
    {
        return static function (Event $event) use ($what): void {
            EventBridgeListener::$heard[] = $what;
        };
    }

    /** The object the legacy dispatcher dispatches on. */
    private function legacyInner(): EventDispatcherInterface
    {
        $events = Idno::site()->events();

        return (new \ReflectionProperty($events, 'dispatcher'))->getValue($events);
    }

    /** Catches: a filter listener that must run before another moving after it, because the two kinds were ordered apart. */
    public function testLegacyAndContainerListenersRunInPriorityOrder(): void
    {
        $this->listen(EventBridgeListener::ORDER_EVENT, $this->hearing('legacy 20'), 20);
        $this->listen(EventBridgeListener::ORDER_EVENT, $this->hearing('legacy 10'), 10);
        $this->listen(EventBridgeListener::ORDER_EVENT, $this->hearing('legacy 5'), 5);
        $this->listen(EventBridgeListener::ORDER_EVENT, $this->hearing('legacy -5'), -5);

        Idno::site()->events()->triggerEvent(EventBridgeListener::ORDER_EVENT);

        // At one priority the container's listener comes first: it was added when the container built the dispatcher.
        $this->assertSame(['legacy 20', 'container 10', 'legacy 10', 'legacy 5', 'container 0', 'legacy -5'], EventBridgeListener::$heard);
    }

    /** Catches: a container listener's change to `$event->response()` lost before a legacy listener or the code that triggered the event sees it. */
    public function testAContainerListenerReceivesTheLegacyEventAndCanChangeItsResponse(): void
    {
        $this->listen(EventBridgeListener::RESPONSE_EVENT, static function (Event $event): void {
            $event->setResponse($event->response() . ' legacy');
        }, -10);

        $this->assertSame('start container legacy', Idno::site()->events()->triggerEvent(EventBridgeListener::RESPONSE_EVENT, [], 'start'));
    }

    /** Catches: a container listener written for an event's earlier name no longer hearing it once the event was renamed. */
    public function testAContainerListenerOnTheOldNameHearsTheRenamedEvent(): void
    {
        Idno::site()->events()->triggerEvent(WebSub::PING_EVENT, []);
        Idno::site()->events()->triggerEvent(\Tests\Core\WebSubCompatibilityTest::OLD_EVENT, []);

        $this->assertSame(['ping', 'ping'], EventBridgeListener::$heard);
    }

    /**
     * Catches: debug-mode workers and the test process growing by tens of megabytes, and running many times slower, because every legacy event
     * is traced.
     */
    public function testLegacyEventsDoNotGoThroughTheTracingDispatcher(): void
    {
        $inner = $this->legacyInner();
        $this->assertNotInstanceOf(TraceableEventDispatcher::class, $inner);
        $this->assertTrue($inner->hasListeners(EventBridgeListener::ORDER_EVENT), 'it is the dispatcher the container\'s listeners are on');

        $tracer = Idno::container()->get('event_dispatcher');
        $this->assertInstanceOf(TraceableEventDispatcher::class, $tracer, 'the tests run in debug mode, where the kernel\'s dispatcher traces');
        $called = count($tracer->getCalledListeners());
        $this->listen(EventBridgeListener::ORDER_EVENT, $this->hearing('legacy 0'));

        Idno::site()->events()->triggerEvent(EventBridgeListener::ORDER_EVENT);

        $this->assertContains('legacy 0', EventBridgeListener::$heard);
        $this->assertCount($called, $tracer->getCalledListeners(), 'the tracer saw nothing of the legacy event');
    }
}
