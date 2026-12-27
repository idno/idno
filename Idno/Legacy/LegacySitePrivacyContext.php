<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\SiteSettings;
use Idno\Core\Idno;
use Idno\Queue\SitePrivacyContext;

/**
 * Keeps a queue worker's idea of whether the site is private current, over the legacy settings: the stored `walled_garden` replaces the worker's copy of it, with one read of the stored
 * settings, so a job that starts after the site went private (or public) acts on that.
 */
final class LegacySitePrivacyContext implements SitePrivacyContext
{
    /**
     * Takes the site settings, which say whether the boot configuration fixes `walled_garden`.
     */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /**
     * Reads the stored `walled_garden` setting again and uses it in place of the worker's copy, unless the boot configuration sets it.
     */
    public function refresh(): void
    {
        if ($this->settings->isOverridden('walled_garden')) {
            return;
        }
        $stored = Idno::site()->db()->getAnyRecord('config');
        if (!is_array($stored)) {
            return;
        }
        $private = $stored['walled_garden'] ?? null;
        if ($private !== $this->settings->get('walled_garden')) {
            $this->settings->set('walled_garden', $private);
        }
    }
}
