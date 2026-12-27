<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\UserContext;

/**
 * A UserContext that records who is logged on, and knows which users exist.
 */
class RecordingUserContext implements UserContext
{
    public ?string $loggedOn = null;

    /**
     * Keeps the log to write to and the users that exist.
     *
     * @param \ArrayObject|null $log Where each switch on and off is appended; null for none.
     * @param list<string>|null $existing the uuids of the users that exist (null: all of them)
     */
    public function __construct(private readonly ?\ArrayObject $log = null, private readonly ?array $existing = null)
    {
    }

    /**
     * Runs the work as the user: records on and off in the log, and refuses a user who is not among those that exist.
     *
     * @param string
     * null $uuid The user to run as.
     * @param callable $work What to run.
     * @return mixed What the work returned.
     */
    public function runAs(?string $uuid, callable $work): mixed
    {
        $this->log?->append('on ' . ($uuid ?? 'null'));
        try {
            if ($uuid !== null && $this->existing !== null && !in_array($uuid, $this->existing, true)) {
                throw new \RuntimeException('Invalid user (' . $uuid . ') given for runAsContext, aborting');
            }
            $this->loggedOn = $uuid;

            return $work();
        } finally {
            $this->loggedOn = null;
            $this->log?->append('off');
        }
    }

    /** Records that nobody is logged on. */
    public function ensureNobodyLoggedOn(): void
    {
        $this->loggedOn = null;
    }
}
