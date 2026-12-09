<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\SiteLanguageContext;

/**
 * A SiteLanguageContext that runs the work as it is and records that it did.
 */
class RecordingSiteLanguageContext implements SiteLanguageContext
{
    public int $runs = 0;

    public function run(\Closure $work): mixed
    {
        ++$this->runs;

        return $work();
    }
}
