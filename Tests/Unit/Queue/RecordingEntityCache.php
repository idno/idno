<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\EntityCache;

/**
 * An EntityCache that counts how often it was emptied (and can be made to fail).
 */
class RecordingEntityCache implements EntityCache
{
    public int $cleared = 0;

    /**
     * Keeps the failure to throw when the cache is emptied, if any.
     *
     * @param \Throwable
     * null $failure What `clear()` throws after counting; null for none.
     */
    public function __construct(private readonly ?\Throwable $failure = null)
    {
    }

    /** Counts the call, then throws the failure if there is one. */
    public function clear(): void
    {
        ++$this->cleared;
        if ($this->failure !== null) {
            throw $this->failure;
        }
    }
}
