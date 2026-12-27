<?php

declare(strict_types=1);

namespace Idno\Upgrade;

/**
 * A site that comes from 1.x keeps the pages its plugins registered: when its settings enter the new schema (the copy of a 1.x database, the import of
 * a MongoDB site), the stored list of plugins gets the plugin that serves a 1.x plugin's page classes, LegacyPages. Every such site gets it, whether or
 * not it has a plugin that needs it; the administrator can switch it off once none does. A fresh install never has it on.
 *
 * It happens exactly there, once: the settings of a site enter the new schema only when it is carried over, never again on a later upgrade run, so a
 * plugin an administrator later switches off is never switched on again.
 *
 * Pure: a settings document in, a settings document out; it knows nothing of the running site. The plugin declares no database indexes and listens to
 * no event of its own enabling, so adding it to the list is all that enabling it means. A plugin the server's configuration bars is on the stored list
 * all the same and is never loaded, as for any plugin.
 */
final class LegacyPagesPlugin
{
    public const PLUGIN = 'LegacyPages';

    /**
     * The settings, with the plugin on the stored list of plugins where the site will run it, next to every plugin it ran before (StoredPlugins::with():
     * a site that had no stored list keeps its defaults, and a list the boot configuration pins is allowed for).
     *
     * @param array<int|string, mixed> $settings The site's settings document
     * @param array<int|string, mixed> $boot     the boot configuration (BootConfig::all())
     *
     * @return array<int|string, mixed> The settings document with the plugin added to its stored list of plugins
     */
    public static function added(array $settings, array $boot = []): array
    {
        return StoredPlugins::with($settings, $boot, self::PLUGIN);
    }
}
