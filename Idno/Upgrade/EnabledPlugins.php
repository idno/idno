<?php

declare(strict_types=1);

namespace Idno\Upgrade;

use Doctrine\DBAL\Connection;
use Idno\Config\BootConfig;
use Idno\Storage\SettingsRecordStore;

/**
 * The plugins the site has enabled, decided without the legacy application (the upgrade runs while
 * it is not booted), by the rule Idno\Core\Config and Idno\Core\Plugins load them with:
 *
 *  - Config merges the boot configuration over the stored settings with array_replace_recursive():
 *    a boot `plugins` list replaces the stored `plugins` list index by index (`[IndiePub]` over
 *    `[Status, Text, Photo]` is `[IndiePub, Text, Photo]`; an empty boot list leaves the stored one);
 *    `prerequisiteplugins`, `alwaysplugins` and `antiplugins` are never read from the settings
 *    (Config drops them);
 *  - Plugins loads the prerequisites first, then the plugins plus `alwaysplugins`, less
 *    `antiplugins` (not from the prerequisites).
 *
 * The stored list is the `plugins` row of `idno_settings`: none when the
 * table or a row is not there (legacy would then fall back to its defaults for a site with no saved
 * settings at all; the upgrade reconciles only what is recorded or pinned). Any other database error
 * is thrown. Names are plugin directory names (`[A-Za-z0-9_]+`; anything else is left out), each once,
 * in that order. Reading is one statement; it never writes.
 */
final class EnabledPlugins
{
    /**
     * @param BootConfig $config the boot configuration, which can pin, require, forbid or always run plugins
     * @param Connection $connection the site's database connection, which the stored settings are read through
     */
    public function __construct(
        private readonly BootConfig $config,
        private readonly Connection $connection,
    )
    {
    }

    /**
     * The names of the plugins the site runs, from the stored list and the boot configuration, in the order they load.
     *
     * @return list<string> the plugin directory names, each once
     *
     * @throws \Doctrine\DBAL\Exception when the settings cannot be read for any reason but their
     *                                    table not being there
     */
    public function names(): array
    {
        $stored = $this->stored();
        $plugins = self::list(array_replace_recursive($stored['plugins'] ?? [], self::array($this->config->get('plugins'))));
        $prerequisites = self::list($this->config->get('prerequisiteplugins'));
        $anti = self::list($this->config->get('antiplugins'));
        $names = $prerequisites;
        foreach ([...$plugins, ...self::list($this->config->get('alwaysplugins'))] as $name) {
            if (!in_array($name, $anti, true)) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The stored `plugins` setting (decoded), by name; [] when the table
     * is not there.
     *
     * @return array<string, mixed> the decoded stored settings that were read, by setting name (an empty array when the table is missing)
     */
    private function stored(): array
    {
        try {
            $rows = $this->connection->fetchAllKeyValue(
                'select name, value from ' . SettingsRecordStore::TABLE . ' where name = ?',
                ['plugins'],
            );
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
            return [];
        }

        return array_map(static fn (mixed $value): mixed => is_string($value) ? json_decode($value, true) : null, $rows);
    }

    /**
     * A value that is an array, or an empty array when it is not.
     *
     * @return array<int|string, mixed> the value itself when it is an array
     */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * A list of plugin names from a configured value: names that are not plugin directory names are left out and renamed plugins are given their current names.
     *
     * @return list<string> the valid names, or an empty list when the value is not an array
     */
    private static function list(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return \Idno\Config\RenamedPlugins::current(array_filter($value, static fn (mixed $name): bool => is_string($name) && preg_match('/^[A-Za-z0-9_]+$/', $name) === 1));
    }
}
