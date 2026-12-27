<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\EventTrigger;
use Idno\Queue\QueuedEvent;
use Idno\Queue\QueuedEventHandler;
use Idno\Queue\UserContext;
use PHPUnit\Framework\TestCase;

/** What the handler of a queued event does around the event: triggers it with its data, runs it as the user it names (or nobody), logs that user off even when it fails, and reads the site's language and privacy again each time. */
final class QueuedEventHandlerTest extends TestCase
{
    public function testItTriggersTheEventWithItsData(): void
    {
        $trigger = new RecordingEventTrigger('result');
        $handler = new QueuedEventHandler($trigger, new RecordingUserContext(), new RecordingSiteLanguageContext(), new RecordingSitePrivacyContext());

        $result = $handler(new QueuedEvent('default', 'syndicate', ['a' => 1, 'b' => [2]], null));

        $this->assertSame([['syndicate', ['a' => 1, 'b' => [2]]]], $trigger->triggered);
        $this->assertSame('result', $result, 'what the listeners returned is the handler\'s result');
    }

    // Catches: a job that acts on the site's privacy as it was when the worker started, not as an administrator has set it since.
    public function testTheSitesPrivacyIsReadAgainBeforeEachEvent(): void
    {
        $privacy = new RecordingSitePrivacyContext();
        $handler = new QueuedEventHandler(new RecordingEventTrigger(true), new RecordingUserContext(), new RecordingSiteLanguageContext(), $privacy);

        $handler(new QueuedEvent('default', 'syndicate', [], null));
        $handler(new QueuedEvent('default', 'syndicate', [], null));

        $this->assertSame(2, $privacy->refreshed);
    }

    public function testItLogsTheUserOnAndOffAroundTheEvent(): void
    {
        $log = new \ArrayObject();
        $handler = new QueuedEventHandler(new RecordingEventTrigger(true, $log), new RecordingUserContext($log), new RecordingSiteLanguageContext($log), new RecordingSitePrivacyContext());

        $handler(new QueuedEvent('default', 'syndicate', [], 'https://example.com/user/1'));

        $this->assertSame(['on https://example.com/user/1', 'language', 'trigger syndicate', 'language done', 'off'], $log->getArrayCopy(), 'the event is handled in the site\'s language, inside the user\'s turn');
    }

    public function testAnEventWithNoUserRunsAsNobody(): void
    {
        $log = new \ArrayObject();
        $handler = new QueuedEventHandler(new RecordingEventTrigger(true, $log), new RecordingUserContext($log), new RecordingSiteLanguageContext(), new RecordingSitePrivacyContext());

        $handler(new QueuedEvent('default', 'syndicate', [], null));

        $this->assertSame(['on null', 'trigger syndicate', 'off'], $log->getArrayCopy());
    }

    public function testAFailingEventDoesNotLeaveItsUserLoggedOn(): void
    {
        $log = new \ArrayObject();
        $trigger = new RecordingEventTrigger(true, $log, new \RuntimeException('listener failed'));
        $context = new RecordingUserContext($log);
        $handler = new QueuedEventHandler($trigger, $context, new RecordingSiteLanguageContext(), new RecordingSitePrivacyContext());

        try {
            $handler(new QueuedEvent('default', 'syndicate', [], 'https://example.com/user/1'));
            $this->fail('The exception was swallowed.');
        } catch (\RuntimeException $e) {
            $this->assertSame('listener failed', $e->getMessage());
        }

        $this->assertSame(['on https://example.com/user/1', 'trigger syndicate', 'off'], $log->getArrayCopy());
        $this->assertNull($context->loggedOn, 'nobody is logged on afterwards');
    }

    public function testAnErrorIsNotSwallowedEither(): void
    {
        $context = new RecordingUserContext();
        $handler = new QueuedEventHandler(new RecordingEventTrigger(true, null, new \TypeError('wrong type')), $context, new RecordingSiteLanguageContext(), new RecordingSitePrivacyContext());

        $this->expectException(\TypeError::class);
        try {
            $handler(new QueuedEvent('default', 'syndicate', [], 'https://example.com/user/1'));
        } finally {
            $this->assertNull($context->loggedOn);
        }
    }

    public function testAnEventForAUserThatNoLongerExistsThrowsAndTriggersNothing(): void
    {
        $trigger = new RecordingEventTrigger();
        $context = new RecordingUserContext(null, ['https://example.com/user/1']);
        $handler = new QueuedEventHandler($trigger, $context, new RecordingSiteLanguageContext(), new RecordingSitePrivacyContext());

        try {
            $handler(new QueuedEvent('default', 'syndicate', [], 'https://example.com/user/gone'));
            $this->fail('A missing user did not throw.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('https://example.com/user/gone', $e->getMessage());
        }

        $this->assertSame([], $trigger->triggered);
        $this->assertNull($context->loggedOn);
    }
}
