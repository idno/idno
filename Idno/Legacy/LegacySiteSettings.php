<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Config\SiteSettings;
use Idno\Core\Config;

/**
 * The site's settings (`SiteSettings`), held in the legacy `Idno\Core\Config` object. A setting that the boot configuration (`config.ini`,
 * `config.json` or the environment) sets is overridden: it can be read but not changed here.
 */
final class LegacySiteSettings implements SiteSettings
{
    /**
     * @param Config $config The legacy configuration object that holds the settings
     * @param BootConfig $bootConfig The boot configuration, which says which settings are pinned
     */
    public function __construct(
        private readonly Config $config,
        private readonly BootConfig $bootConfig,
    )
    {
    }

    /**
     * The setting, or `$default` when it is not set.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->config->config) ? $this->config->config[$key] : $default;
    }

    /**
     * Sets the setting in memory (see save()). Throws a `\LogicException` when the boot configuration sets it.
     */
    public function set(string $key, mixed $value): void
    {
        if ($this->isOverridden($key)) {
            throw new \LogicException(sprintf('Setting "%s" is set in config.ini, config.json or the environment and cannot be changed.', $key));
        }
        $this->config->config[$key] = $value;
    }

    /**
     * Whether the boot configuration sets this setting, so that a stored value would be ignored.
     */
    public function isOverridden(string $key): bool
    {
        return $this->bootConfig->has($key);
    }

    /**
     * Stores the settings in the database.
     */
    public function save(): void
    {
        $this->config->save();
    }
}
