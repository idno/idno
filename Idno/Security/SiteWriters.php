<?php

declare(strict_types=1);

namespace Idno\Security;

/**
 * Whether the site lets a member write (create content, change their own settings). `Idno\Legacy\LegacySiteWriters` answers over the legacy application,
 * where a plugin can veto a member through the event `canWrite/site`; `CanWriteVoter` is the only caller.
 */
interface SiteWriters
{
    public function canWrite(string $uuid): bool;
}
