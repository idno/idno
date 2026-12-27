<?php

declare(strict_types=1);

namespace Idno\Upgrade;

use Idno\Core\Config;

/**
 * The stored list of plugins of a site that is carried over, with one more plugin switched on, so that the site runs every plugin it ran before and
 * that one too. It follows the rule Idno\Core\Config loads the list by:
 *
 *  - a stored list that is missing or empty is no list: the site runs on the default plugins (Config::INITIAL_PLUGINS, which the boot configuration's
 *    `initial_plugins` replaces entry by entry, after its `default_plugins`). Making a list of the one plugin would drop the defaults, so the list
 *    made is the defaults and the plugin;
 *  - the boot configuration's `plugins` replaces the stored list entry by entry (array_replace_recursive() in Config::loadIniFiles()), so a name
 *    appended at a place the boot list also fills would be overwritten. The plugin is put past the end of the boot list, and the places in between
 *    hold the boot list's own names (which the boot list overwrites anyway).
 *
 * Pure: a settings document and the boot configuration in, the list out.
 */
final class StoredPlugins
{
    /**
     * The settings, with the plugin on the stored list where the site will run it. Entries of the stored list that are not strings (a number, a nested
     * list) are dropped and the list is numbered from 0; the strings keep their order. A list that already runs the plugin is only renumbered (a missing or empty one becomes the defaults).
     *
     * @param array<int|string, mixed> $settings the settings document
     * @param array<int|string, mixed> $boot     the boot configuration (BootConfig::all())
     *
     * @return array<int|string, mixed> the settings document with its `plugins` list set
     */
    public static function with(array $settings, array $boot, string $plugin): array
    {
        $plugins = isset($settings['plugins']) && is_array($settings['plugins']) ? array_values(array_filter($settings['plugins'], 'is_string')) : [];
        if ($plugins === []) {
            $plugins = self::defaults($boot);
        }
        $pinned = isset($boot['plugins']) && is_array($boot['plugins']) ? $boot['plugins'] : [];
        if (!self::runs($plugins, $pinned, $plugin)) {
            while (array_key_exists(count($plugins), $pinned)) {
                $name = $pinned[count($plugins)];
                $plugins[] = is_string($name) ? $name : $plugin;
            }
            $plugins[] = $plugin;
        }
        $settings['plugins'] = $plugins;

        return $settings;
    }

    /**
     * Whether the plugin is on the list at a place the boot configuration's list does not overwrite, or on the boot list itself.
     *
     * @param list<string>             $plugins the stored list, numbered from 0
     * @param array<int|string, mixed> $pinned  the boot configuration's `plugins` list, which overwrites the stored entries at its places
     * @param string                   $plugin  the plugin's name
     */
    private static function runs(array $plugins, array $pinned, string $plugin): bool
    {
        return in_array($plugin, array_replace($plugins, $pinned), true);
    }

    /**
     * The plugins Config::init() gives a site whose settings hold no list: its `default_plugins` and then its `initial_plugins`, each once.
     *
     * @param array<int|string, mixed> $boot the boot configuration, which can add to the default and initial plugins
     *
     * @return list<string> the plugin names, each once
     */
    private static function defaults(array $boot): array
    {
        $initial = array_replace(Config::INITIAL_PLUGINS, isset($boot['initial_plugins']) && is_array($boot['initial_plugins']) ? $boot['initial_plugins'] : []);
        $defaults = isset($boot['default_plugins']) && is_array($boot['default_plugins']) ? $boot['default_plugins'] : [];
        if ($initial !== []) {
            $defaults = $defaults !== [] ? array_merge($defaults, $initial) : $initial;
        }

        return array_values(array_unique(array_filter($defaults, 'is_string')));
    }
}
