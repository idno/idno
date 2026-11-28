<?php

declare(strict_types=1);

namespace Idno\Core;

/**
 * Who gets the HomepageTypes plugin switched on, once. Core's home page lists every content type; the plugin is what reads a stored choice of types
 * (the setting `default_feed_content`). A site that had made such a choice keeps it: the first time the settings are loaded without the marker
 * `homepage_types_migrated`, the plugin is added to the stored list of plugins, and the marker is written either way, so that an administrator who
 * switches the plugin off finds it stays off.
 */
final class HomepageTypesSwitchOn
{
    public const PLUGIN = 'HomepageTypes';

    public const MARKER = 'homepage_types_migrated';

    /**
     * The settings document to store, or null when the marker is already in it (nothing to do, whatever else it holds).
     *
     * @param array<string, mixed>        $stored         the stored settings document, as it is read just now
     * @param array<string, mixed>        $bootConfig     the boot configuration (`antiplugins`, `alwaysplugins`, `prerequisiteplugins`)
     * @param bool                        $pluginExists   whether the plugin's directory is there
     * @param array<int|string, mixed>    $pluginsInUse   the plugins the site loads now, used when the document holds no list of its own
     *
     * @return array<string, mixed>|null
     */
    public static function apply(array $stored, array $bootConfig, bool $pluginExists, int $now, array $pluginsInUse): ?array
    {
        if (array_key_exists(self::MARKER, $stored)) {
            return null;
        }

        $document = $stored;
        $document[self::MARKER] = $now;
        if (self::hasChosen($stored['default_feed_content'] ?? null) && $pluginExists && !self::isBarred($bootConfig)) {
            $plugins = isset($stored['plugins']) && is_array($stored['plugins']) && $stored['plugins'] !== [] ? $stored['plugins'] : $pluginsInUse;
            if (!in_array(self::PLUGIN, $plugins, true)) {
                $plugins[] = self::PLUGIN;
            }
            $document['plugins'] = array_values($plugins);
        }

        return $document;
    }

    /** Whether a stored home page choice names at least one content type. */
    private static function hasChosen(mixed $choice): bool
    {
        if (!is_array($choice)) {
            return false;
        }
        foreach ($choice as $name) {
            if (is_string($name) && $name !== '') {
                return true;
            }
        }

        return false;
    }

    /** The rule of `Plugins::isAllowed()`: listed in `antiplugins`, and neither a prerequisite nor always on. */
    private static function isBarred(array $bootConfig): bool
    {
        $listed = static fn (string $name): bool => is_array($bootConfig[$name] ?? null) && in_array(self::PLUGIN, $bootConfig[$name], true);

        return $listed('antiplugins') && !$listed('prerequisiteplugins') && !$listed('alwaysplugins');
    }
}
