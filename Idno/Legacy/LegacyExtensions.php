<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Core\Themes;
use Idno\Http\Controller\Admin\Extensions;
use Idno\Storage\ConnectionParameters;
use Idno\Storage\IndexedFields;

/**
 * What the plugins and themes pages ask the site, over the legacy application: facts only (what the site stores and loads and what is on the disk),
 * never a rule about which name is acceptable or what to list: those are in the service (`ExtensionPages`).
 */
final class LegacyExtensions implements Extensions
{
    public function storedPlugins(): array
    {
        return Idno::site()->plugins()->getStored();
    }

    public function loadedPlugins(): array
    {
        return Idno::site()->plugins()->getLoaded();
    }

    public function pluginIsHidden(string $name): bool
    {
        return !Idno::site()->plugins()->isVisible($name);
    }

    public function pluginExists(string $name): bool
    {
        $config = Idno::site()->config();
        $roots = [(string) $config->path . '/IdnoPlugins'];
        if (!empty($config->external_plugin_path)) {
            $roots[] = (string) $config->external_plugin_path . '/IdnoPlugins';
        }

        return self::isDirectoryOf($name, $roots);
    }

    public function pluginIsStored(string $name): bool
    {
        return in_array($name, (array) (Idno::site()->config()->config['plugins'] ?? []), true);
    }

    public function pluginIsAlwaysOn(string $name): bool
    {
        $boot = Idno::site()->config()->ini_config;

        return in_array($name, (array) ($boot['alwaysplugins'] ?? []), true) || in_array($name, (array) ($boot['prerequisiteplugins'] ?? []), true);
    }

    public function pluginIsBarred(string $name): bool
    {
        return !Idno::site()->plugins()->isAllowed($name);
    }

    public function themeIsPinned(): bool
    {
        // The built-in look's old name and a retired theme's are no theme (`Themes::resolve()`): pinning one pins nothing a choice here would change
        $boot = Idno::site()->config()->ini_config;

        return array_key_exists('theme', $boot) && Themes::resolve((string) $boot['theme']) !== '';
    }

    public function enablePlugin(string $name): bool
    {
        return Idno::site()->plugins()->enable($name) === true;
    }

    public function disablePlugin(string $name): bool
    {
        return Idno::site()->plugins()->disable($name) === true;
    }

    /**
     * Creates the indexes that the plugin's entity classes declare (#[IndexedField]). A site whose database is not SQL (a backend class a plugin
     * supplies) has none and is skipped. Any failure (a missing or broken service included) is logged, and never stops the plugin from being enabled.
     */
    public function reconcilePluginIndexes(string $name, ?string $directory = null): bool
    {
        if ($directory === null) {
            $config = Idno::site()->config();
            $directory = $config->path . '/IdnoPlugins/' . $name;
            if (!is_dir($directory) && !empty($config->external_plugin_path)) {
                $directory = $config->external_plugin_path . '/IdnoPlugins/' . $name;
            }
        }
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

    public function storedThemes(): array
    {
        return Idno::site()->themes()->getStored();
    }

    public function currentTheme(): string
    {
        return (string) Idno::site()->themes()->get();
    }

    public function themeExists(string $name): bool
    {
        $themes = (string) Idno::site()->config()->path . '/Themes';

        return self::isDirectoryOf($name, [$themes]) && is_file($themes . '/' . $name . '/theme.ini');
    }

    public function themeHasPreview(string $directory): bool
    {
        return file_exists($directory . 'preview.png');
    }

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
     * @param list<string> $roots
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
