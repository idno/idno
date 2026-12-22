<?php

declare(strict_types=1);

namespace Tests\Unit\Queue;

use Idno\Queue\SitePrivacyContext;

/**
 * A SitePrivacyContext that counts how often the setting was read again.
 */
final class RecordingSitePrivacyContext implements SitePrivacyContext
{
    public int $refreshed = 0;

    public function refresh(): void
    {
        $this->refreshed++;
    }
}
