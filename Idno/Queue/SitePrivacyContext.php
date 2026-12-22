<?php

declare(strict_types=1);

namespace Idno\Queue;

/**
 * Whether the site is private, as the worker knows it. A worker lives for hours and reads the settings once when it starts; an administrator who makes
 * the site private afterwards must not find it still announcing posts to other servers, so each event starts by bringing the setting up to date
 * (Idno\Legacy\LegacySitePrivacyContext is the adapter over the legacy application's settings).
 */
interface SitePrivacyContext
{
    /**
     * Reads the site's private setting (`walled_garden`) as it is stored now, one statement, and makes it the one in memory. A setting that the
     * configuration file or the environment pins is left as it is.
     */
    public function refresh(): void;
}
