<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Config\SiteSettings;

/**
 * Whether an administrator has turned syncing on for the site (`atmosphere_enabled`). A site that turned it on when the plugin was called
 * StandardSiteSync stored it as `standardsitesync_enabled`, which counts until the setting is saved again under the new name.
 */
final class SyncSettings
{
    public const KEY = 'atmosphere_enabled';

    public const EARLIER_KEY = 'standardsitesync_enabled';

    /**
     * Takes the site settings the flag is read from.
     */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /**
     * Whether syncing is on for the site.
     */
    public function enabled(): bool
    {
        $enabled = $this->settings->get(self::KEY);

        return !empty($enabled !== null ? $enabled : $this->settings->get(self::EARLIER_KEY));
    }

    /** Is the setting fixed by the site's configuration (so a page cannot change it)? */
    public function isFixed(): bool
    {
        return $this->settings->isOverridden(self::KEY)
            || ($this->settings->get(self::KEY) === null && $this->settings->isOverridden(self::EARLIER_KEY));
    }

    /**
     * Stores the administrator's choice.
     */
    public function save(bool $enabled): void
    {
        $this->settings->set(self::KEY, $enabled);
        $this->settings->save();
    }
}
