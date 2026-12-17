<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\SiteSettings;
use Idno\Core\Idno;
use Idno\Queue\SitePrivacyContext;

/**
 * The queue's SitePrivacyContext over the legacy settings: the stored `walled_garden` replaces the worker's copy of it, with one read of the stored
 * settings, so a job that starts after the site went private (or public) acts on that.
 */
final class LegacySitePrivacyContext implements SitePrivacyContext
{
    public function __construct(private readonly SiteSettings $settings)
    {
    }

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
