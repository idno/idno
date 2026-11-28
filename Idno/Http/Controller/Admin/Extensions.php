<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * What the plugins and themes pages ask the site: the legacy application implements it (`Idno\Legacy\LegacyExtensions`), so the pages' service is built
 * and tested without it. Facts only: which plugins to list, which name is acceptable and what is shown are the service's.
 */
interface Extensions
{
    /**
     * The plugins found in the plugins directory (those the site allows), by name, each with its `Plugin description`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function storedPlugins(): array;

    /**
     * The plugins this request loaded, by name.
     *
     * @return array<string, mixed>
     */
    public function loadedPlugins(): array;

    /** Whether the site's configuration hides the plugin from the plugins page (`hiddenplugins`). */
    public function pluginIsHidden(string $name): bool;

    /**
     * Whether a plugin of exactly this name is in the plugins directory (or the external one the configuration names): a directory whose name is
     * this one, letter for letter, in the directory's own listing. A name is never turned into a path to ask the file system about.
     */
    public function pluginExists(string $name): bool;

    /** Adds the plugin to the stored list and saves it; false when it was not added. The plugin runs on the next request. */
    public function enablePlugin(string $name): bool;

    /** Takes the plugin off the stored list and saves it; false when it was not on the list. */
    public function disablePlugin(string $name): bool;

    /**
     * Creates the indexes the plugin's entity classes declare (`#[IndexedField]`), in its directory (found as the plugin is found when none is given).
     * A site whose database is not SQL has none, and that is a success. False when they could not be created: the failure is logged here.
     */
    public function reconcilePluginIndexes(string $name, ?string $directory = null): bool;

    /**
     * The themes found in the themes directory (those the site does not hide) and the built-in look, which is the one named ''; each with its
     * `Theme description` (a `path` and a `url` for an installed theme).
     *
     * @return array<string, array<string, mixed>>
     */
    public function storedThemes(): array;

    /** The theme the site loads ('' when none: the built-in look). */
    public function currentTheme(): string;

    /** Whether a theme of exactly this name is in the themes directory (a directory with a `theme.ini`), letter for letter, in the directory's own listing. */
    public function themeExists(string $name): bool;

    /** Whether the directory (with its trailing slash) holds a `preview.png`. */
    public function themeHasPreview(string $directory): bool;

    /** Stores the theme the site uses ('' for none, `default` for the built-in look as its card names it) and saves the settings. */
    public function setTheme(string $name): void;
}
