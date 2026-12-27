<?php

declare(strict_types=1);

namespace Idno\Config;

/**
 * Admin-editable site settings, stored in the database.
 *
 * A setting that the boot configuration pins (config.ini, config.json or the environment) reads as the pinned
 * value and cannot be changed here. Change a setting, then call save() to write it.
 */
interface SiteSettings
{
    /**
     * The stored value for $key, the pinned value when the boot configuration sets it, or $default.
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Changes a setting in memory; call save() to write it to the database.
     *
     * @param string $key The name of the setting
     * @param mixed $value The new value
     *
     * @throws \LogicException when the setting is pinned by the boot configuration
     */
    public function set(string $key, mixed $value): void;

    /**
     * True when the boot configuration (file or environment) pins this setting.
     */
    public function isOverridden(string $key): bool;

    /**
     * Writes the settings changed with set() to the database.
     */
    public function save(): void;
}
