<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * What the administration pages ask the site: the legacy application implements it (`Idno\Legacy\LegacySiteAdministration`), so the pages' service
 * is built and tested without it.
 */
interface SiteAdministration
{
    /** The address of the first content type that can be created, where the welcome page's "write your first post" link goes; '' when there is none. */
    public function firstComposeUrl(): string;

    /** Whether the site has a mail server entered (`smtp_host`). */
    public function mailIsSetUp(): bool;

    /** Whether the site's events run in a worker rather than in the request. */
    public function queueIsAsynchronous(): bool;

    /**
     * The named report of the statistics page, or every report when the name is empty (the listeners of `statistics/gather` add theirs).
     *
     * @return array<mixed>
     */
    public function statistics(string $report): array;

    /** Lets go of the PHP session (a request that has been let in and reads nothing of it afterwards must not hold the session's lock while it waits on something slow). */
    public function releaseSession(): void;

    /** The version of this release (`2.0.0`), without its build. */
    public function installedVersion(): string;

    /** The build of this release. */
    public function build(): string;

    /** Whether this is a packaged release (it names a revision) and not a git checkout. */
    public function isPackaged(): bool;

    /** Whether the request came over HTTPS. */
    public function isSecure(): bool;

    /** The PHP version this server runs. */
    public function phpVersion(): string;

    public function isExtensionLoaded(string $extension): bool;

    /** How many records the `config` collection holds (there should be one). */
    public function configRecordCount(): int;

    /** The `filesystem` setting ('' when none). */
    public function filesystem(): string;

    /**
     * What the server says of the configured upload folder: whether one is configured, where it resolves to (with a trailing slash; null when it
     * resolves nowhere) and whether that is a directory that can be read and written.
     *
     * @return array{configured: bool, resolved: ?string, directory: bool, readable: bool, writable: bool}
     */
    public function uploadFolder(): array;

    /**
     * The quick checks with the listeners of `diagnostics/basics` given the chance to add theirs. A listener that answers anything but a list changes nothing.
     *
     * @param array<string, mixed> $basics
     *
     * @return array<string, mixed>
     */
    public function filterBasics(array $basics): array;

    /**
     * The settings the diagnostics report prints, as they are, secrets included: `config` (the stored settings) and `ini_config` (what `config.ini` and the
     * environment gave). Only the report asks for them, and it redacts them before it prints any of it.
     *
     * @return array{config: array<mixed>, ini_config: array<mixed>}
     */
    public function configurationForDiagnosticsReport(): array;

    /**
     * The session's data the diagnostics report prints, as it is, secrets included: only the report asks for it, and it redacts it before it prints any of it.
     *
     * @return array<mixed>
     */
    public function sessionForDiagnosticsReport(): array;

    /** The report, after the listeners of `diagnostics/report` have added their own data to it. */
    public function filterDiagnosticsReport(string $report): string;

    /** Whether the administrator may make the site private (the listeners of `site/walledgarden/check` decide; the answer is yes when none says no). */
    public function canMakeSitePrivate(): bool;

    /** The `hub` setting as it is stored (the form shows whether the site uses it: `Config::getHub()` is what it advertises). */
    public function storedHub(): string;

    /**
     * The id of the session the request carries, as it is: only the diagnostics report asks for it, to take it out of the text a plugin adds to the
     * report. It is printed nowhere. '' when there is no session.
     */
    public function sessionIdForDiagnosticsReport(): string;

    /** Whether the site is private now (`walled_garden`). */
    public function isSitePrivate(): bool;

    /**
     * Sets each of the settings it is given, in order, on the site's configuration; lets the listeners of `admin/home/save` (which take no data) change
     * it too; and stores the configuration. A setting that `config.ini` or the environment fixes is set in memory and stored, and is overridden again
     * when the configuration is loaded. True when the settings were stored.
     *
     * @param array<string, string|int|bool> $settings
     */
    public function saveSiteSettings(array $settings): bool;

    /**
     * The content types the site has, as the home page settings form draws them (each a `ContentType`: the form reads its category title and entity class).
     *
     * @return list<object>
     */
    public function contentTypes(): array;

    /**
     * The entity class of each content type the site has.
     *
     * @return list<string>
     */
    public function registeredContentTypeClasses(): array;

    /**
     * The name the form gives each content type (its category title as a slug: `photos`, `statusupdates`), which is what a home page setting holds.
     *
     * @return list<string>
     */
    public function registeredContentTypeNames(): array;

    /**
     * The entity classes the home page lists, as the stored setting names them: a name that is no registered content type has no class, so the list
     * is empty when none is set (or none is a content type).
     *
     * @return list<string>
     */
    public function homepageContentTypeClasses(): array;

    /**
     * Stores the names of the content types the home page lists (`false`: all of them) and says whether they were stored.
     *
     * @param list<string>|false $names
     */
    public function saveHomepageContentTypes(array|false $names): bool;

    /** The release's version and build (`2.0.0+2026112801`). */
    public function version(): string;
}
