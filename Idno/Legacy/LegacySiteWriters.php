<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Security\SiteWriters;

/**
 * Whether the site lets a member write, over the legacy application: `Idno::canWrite()`, which a plugin can veto through the event `canWrite/site`.
 */
final class LegacySiteWriters implements SiteWriters
{
    /**
     * Whether the member with this id may write on the site.
     */
    public function canWrite(string $id): bool
    {
        return (bool) Idno::site()->canWrite($id);
    }
}
