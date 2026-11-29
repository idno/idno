<?php

declare(strict_types=1);

namespace Idno\Upgrade;

/**
 * A site that had chosen which content types its home page lists keeps its choice: when the settings of a site from before this release enter the
 * new schema (the copy of a 1.x database, the import of a MongoDB site), the stored list of plugins gets the plugin that reads that choice,
 * HomepageTypes. It happens exactly there, once, so a plugin an administrator later switches off is never switched on again.
 *
 * Pure: a settings document in, a settings document out; it knows nothing of the running site. The plugin declares no database indexes and listens to
 * no event of its own enabling, so adding it to the list is all that enabling it means. A plugin the server's configuration bars is on the stored list
 * all the same and is never loaded, as for any plugin.
 */
final class HomepageTypesPlugin
{
    public const PLUGIN = 'HomepageTypes';

    /**
     * The settings, with the plugin appended to the list of plugins (once) when a home page choice is stored: the setting
     * `default_feed_content` holds a non-empty list. A settings document with no such choice comes back as it was. When the plugin is added,
     * entries of the stored list of plugins that are not strings (a number, a nested list) are dropped and the list is numbered from 0; the strings keep their order.
     *
     * @param array<int|string, mixed> $settings
     *
     * @return array<int|string, mixed>
     */
    public static function added(array $settings): array
    {
        $choice = $settings['default_feed_content'] ?? null;
        if (!is_array($choice) || $choice === []) {
            return $settings;
        }
        // every entry that is a name is kept, in order, whatever the list's keys; anything else in its place (a scalar, a nested value) is no entry
        $plugins = isset($settings['plugins']) && is_array($settings['plugins']) ? array_values(array_filter($settings['plugins'], 'is_string')) : [];
        if (!in_array(self::PLUGIN, $plugins, true)) {
            $plugins[] = self::PLUGIN;
        }
        $settings['plugins'] = $plugins;

        return $settings;
    }
}
