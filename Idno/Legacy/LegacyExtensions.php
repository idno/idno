<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Http\Controller\Admin\Extensions;
use Idno\Kernel\InstalledPlugins;
use Idno\Storage\ConnectionParameters;
use Idno\Storage\IndexedFields;

/**
 * Adapts the plugins and themes pages to the legacy application: facts only (what the site stores and loads and what is on the disk),
 * never a rule about which name is acceptable or what to list: those are in the controller (`ExtensionsController`).
 */
final class LegacyExtensions implements Extensions
{
    /** The plugins found in the plugins directory, by name, each with its description. */
    public function storedPlugins(): array
    {
        return Idno::site()->plugins()->getStored();
    }

    /** The plugins this request loaded, by name. */
    public function loadedPlugins(): array
    {
        return Idno::site()->plugins()->getLoaded();
    }

    /** Whether the site's configuration hides the plugin from the plugins page (`hiddenplugins`). */
    public function pluginIsHidden(string $name): bool
    {
        return !Idno::site()->plugins()->isVisible($name);
    }

    /** Whether a plugin of exactly this name is in the plugins directory, the external plugin path, or among the installed plugins. */
    public function pluginExists(string $name): bool
    {
        $config = Idno::site()->config();
        $roots = [(string) $config->path . '/IdnoPlugins'];
        if (!empty($config->external_plugin_path)) {
            $roots[] = (string) $config->external_plugin_path . '/IdnoPlugins';
        }

        return self::isDirectoryOf($name, $roots) || self::installedDirectory($name) !== null;
    }

    /** The folder of the installed plugin of that name (from the checkout, `external_plugin_path` or `directloadplugins`), or null. */
    private static function installedDirectory(string $name): ?string
    {
        foreach (InstalledPlugins::discover((string) Idno::site()->config()->path) as $plugin) {
            if ($plugin->name === $name) {
                return $plugin->directory;
            }
        }

        return null;
    }

    /** Whether the name is an entry of the stored list of enabled plugins. */
    public function pluginIsStored(string $name): bool
    {
        return in_array($name, (array) (Idno::site()->config()->config['plugins'] ?? []), true);
    }

    /**
     * Whether the server's configuration keeps the plugin loaded, so a choice here could not take effect: it is a prerequisite, or in `alwaysplugins`, or on
     * the boot `plugins` list (which is merged over the stored list on every load), and is not barred. Only the boot configuration says so: `Config` drops
     * the stored `alwaysplugins`, `antiplugins` and `prerequisiteplugins`, and the boot lists are compared as they are written.
     */
    public function pluginIsAlwaysOn(string $name): bool
    {
        if ($this->pluginIsBarred($name)) {
            return false;
        }

        return in_array($name, self::bootList('prerequisiteplugins'), true)
            || in_array($name, self::bootList('alwaysplugins'), true)
            || in_array($name, self::bootList('plugins'), true);
    }

    /** Whether `antiplugins` keeps the plugin from loading: only a prerequisite is loaded although it is listed there (`Plugins::init()`). */
    public function pluginIsBarred(string $name): bool
    {
        return in_array($name, self::bootList('antiplugins'), true) && !in_array($name, self::bootList('prerequisiteplugins'), true);
    }

    /** Whether the boot configuration has a `theme` at all, whatever its value: it is merged over the stored one on every load, so a choice here never takes effect. */
    public function themeIsPinned(): bool
    {
        return array_key_exists('theme', Idno::site()->config()->ini_config);
    }

    /**
     * A list of the boot configuration (`config.ini` or the environment).
     *
     * @return list<mixed> The entries of the list under `$key`, with renamed plugins brought to their current names; empty when the key is not set
     */
    private static function bootList(string $key): array
    {
        $value = Idno::site()->config()->ini_config[$key] ?? [];

        return \Idno\Config\RenamedPlugins::current($value);
    }

    /** Enables the plugin. True when the plugin manager reports it enabled. */
    public function enablePlugin(string $name): bool
    {
        return Idno::site()->plugins()->enable($name) === true;
    }

    /** Disables the plugin. True when the plugin manager reports it disabled. */
    public function disablePlugin(string $name): bool
    {
        return Idno::site()->plugins()->disable($name) === true;
    }

    /**
     * Creates the indexes that the plugin's entity classes declare (`#[IndexedField]`), looking in `$directory` or, when that is null, in the plugin's own
     * folder. A site whose database is not SQL (a backend class a plugin supplies) has none and is skipped. Index conflicts are logged as warnings. Any
     * failure (a missing or broken service included) is logged and gives false, and never stops the plugin from being enabled.
     */
    public function reconcilePluginIndexes(string $name, ?string $directory = null): bool
    {
        $directory ??= self::installedDirectory($name) ?? Idno::site()->config()->path . '/IdnoPlugins/' . $name;
        try {
            $database = ConnectionParameters::driverFamily(Idno::container()->get(BootConfig::class)->all());
            if ($database !== 'mysql' && $database !== 'sqlite') {
                return true; // Not an SQL site: it has no indexed fields.
            }
            $indexes = Idno::container()->get(IndexedFields::class);
            $indexes->reconcileDirectory($directory);
            foreach ($indexes->conflicts() as $conflict) {
                Idno::site()->logging()->warning('Indexed field of plugin ' . $name . ': ' . $conflict);
            }
        } catch (\Throwable $e) {
            Idno::site()->logging()->error('Could not create the indexes of plugin ' . $name . ': ' . get_class($e) . ': ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /** The themes found in the themes directory, by name, each with its description. */
    public function storedThemes(): array
    {
        return Idno::site()->themes()->getStored();
    }

    /** The name of the theme the site loads; empty for the built-in look. */
    public function currentTheme(): string
    {
        return (string) Idno::site()->themes()->get();
    }

    /** Whether a theme of exactly this name is in the themes directory and has a `theme.ini`. */
    public function themeExists(string $name): bool
    {
        $themes = (string) Idno::site()->config()->path . '/Themes';

        return self::isDirectoryOf($name, [$themes]) && is_file($themes . '/' . $name . '/theme.ini');
    }

    /** Whether the directory (with its trailing slash) holds a `preview.png`. */
    public function themeHasPreview(string $directory): bool
    {
        return file_exists($directory . 'preview.png');
    }

    /**
     * Makes the theme the site's theme and saves the site settings.
     */
    public function setTheme(string $name): void
    {
        $config = Idno::site()->config();
        $config->config['theme'] = $name;
        $config->theme = $name;
        $config->save();
    }

    /**
     * Whether `$name` is the name of a directory in one of `$roots`, as the directory's own listing spells it: the name is compared with each entry
     * and never made into a path to ask about, so a case-insensitive file system does not answer for a spelling the directory does not have.
     *
     * @param list<string> $roots The folders whose entries are searched
     */
    private static function isDirectoryOf(string $name, array $roots): bool
    {
        if ($name === '' || $name === '.' || $name === '..') {
            return false;
        }
        foreach ($roots as $root) {
            $entries = is_dir($root) ? scandir($root) : false;
            if (is_array($entries) && in_array($name, $entries, true) && is_dir($root . '/' . $name)) {
                return true;
            }
        }

        return false;
    }
}
