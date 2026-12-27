<?php

declare(strict_types=1);

namespace Idno\Security;

/**
 * The permissions of the site that are not roles, for `#[IsGranted]`.
 */
final class SitePermission
{
    /**
     * A signed-in member the site lets write: the account pages. Decided by `CanWriteVoter`, so a plugin can refuse a member through the site's
     * `canWrite/site` event.
     */
    public const WRITE = 'IDNO_WRITE';

    /** Not to be built: the class only holds the permission names. */
    private function __construct()
    {
    }
}
