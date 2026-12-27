<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\EventTrigger;

/**
 * An EventTrigger that records what it is asked to trigger.
 */
final class RecordingEventTrigger implements EventTrigger
{
    /** @var list<array{string, array<mixed>}> */
    public array $triggered = [];

    /** Sets what the trigger answers, the log each trigger is added to, and the failure it throws (none by default). */
    public function __construct(private readonly mixed $result = true, private readonly ?\ArrayObject $log = null, private readonly ?\Throwable $failure = null)
    {
    }

    /** Records the event and its data, logs it, then throws the failure if one was set, otherwise answers the set result. */
    public function trigger(string $event, array $data, ?\Closure $keepResponse = null): mixed
    {
        $this->triggered[] = [$event, $data];
        $this->log?->append('trigger ' . $event);
        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->result;
    }
}
