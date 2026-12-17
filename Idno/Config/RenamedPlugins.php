<?php

declare(strict_types=1);

namespace Idno\Config;

/**
 * The bundled plugins that have been renamed. Every list of plugin names that comes from stored settings or from the server's configuration
 * (the enabled list, `alwaysplugins`, `antiplugins`, `prerequisiteplugins`, the upgrade's own reading of them) is passed through `current()`,
 * so a site, or an operator's bar, that names a plugin by its earlier name still means the plugin it meant.
 */
final class RenamedPlugins
{
    /** earlier name => name now */
    public const NAMES = [
        'StandardSiteSync' => 'Atmosphere',
    ];

    /**
     * @param mixed $names a list of plugin names (anything else is dropped)
     *
     * @return list<string> the names with each renamed plugin under its name now, each once, in order
     */
    public static function current(mixed $names): array
    {
        $current = [];
        foreach (is_array($names) ? $names : [] as $name) {
            if (is_string($name) && $name !== '') {
                $current[] = self::NAMES[$name] ?? $name;
            }
        }

        return array_values(array_unique($current));
    }
}
