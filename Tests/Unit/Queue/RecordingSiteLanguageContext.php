<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\SiteLanguageContext;

/**
 * A SiteLanguageContext that runs the work as it is and writes where it started and ended to the log it is given, to show the order of the handler's work.
 */
class RecordingSiteLanguageContext implements SiteLanguageContext
{
    /** Takes the log to write to, if any. */
    public function __construct(private readonly ?\ArrayObject $log = null)
    {
    }

    /** Runs the work as it is, appending `language` to the log before it and `language done` after it. */
    public function run(\Closure $work): mixed
    {
        $this->log?->append('language');
        try {
            return $work();
        } finally {
            $this->log?->append('language done');
        }
    }
}
