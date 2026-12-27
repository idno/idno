<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Core\Event;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Test-environment only (config/services_test.php): container listeners on legacy event names, for Tests\Kernel\EventBridgeTest. They hear
 * only while a test records (`$heard` is a list); the two test events are triggered by nothing else, and the listener on the WebSub ping's
 * earlier name changes nothing.
 */
final class EventBridgeListener
{
    public const ORDER_EVENT = 'test/event-bridge/order';

    public const RESPONSE_EVENT = 'test/event-bridge/response';

    /** @var list<string>|null what the listeners heard, in order, while a test records; null otherwise */
    public static ?array $heard = null;

    /** Container listener of the ordering event at priority 10; records that it ran. */
    #[AsEventListener(event: self::ORDER_EVENT, priority: 10)]
    public function atTen(Event $event): void
    {
        self::hear('container 10');
    }

    /** Container listener of the ordering event at the default priority; records that it ran. */
    #[AsEventListener(event: self::ORDER_EVENT)]
    public function atZero(Event $event): void
    {
        self::hear('container 0');
    }

    /** Adds " container" to the response of the response event, while the test records. */
    #[AsEventListener(event: self::RESPONSE_EVENT)]
    public function answer(Event $event): void
    {
        if (self::$heard !== null) {
            $event->setResponse($event->response() . ' container');
        }
    }

    /** The WebSub ping under the name it had before it was renamed. */
    #[AsEventListener(event: \Tests\Core\WebSubCompatibilityTest::OLD_EVENT, priority: -1000)]
    public function ping(Event $event): void
    {
        self::hear('ping');
    }

    /**
     * Records that a listener ran, while the test is recording.
     *
     * @param string $what The listener's name.
     */
    private static function hear(string $what): void
    {
        if (self::$heard !== null) {
            self::$heard[] = $what;
        }
    }
}
