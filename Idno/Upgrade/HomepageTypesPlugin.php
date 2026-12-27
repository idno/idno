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
     * The settings, with the plugin on the stored list of plugins (where the site will run it, next to every plugin it ran before: StoredPlugins::with())
     * when a home page choice is stored: the setting `default_feed_content` holds a non-empty list. A settings document with no such choice comes back as
     * it was.
     *
     * @param array<int|string, mixed> $settings The stored settings document of the site
     * @param array<int|string, mixed> $boot     the boot configuration (BootConfig::all())
     *
     * @return array<int|string, mixed> The settings document, with the plugin added to the stored plugin list when a home page choice is stored; otherwise the settings unchanged
     */
    public static function added(array $settings, array $boot = []): array
    {
        $choice = $settings['default_feed_content'] ?? null;
        if (!is_array($choice) || $choice === []) {
            return $settings;
        }

        return StoredPlugins::with($settings, $boot, self::PLUGIN);
    }
}
