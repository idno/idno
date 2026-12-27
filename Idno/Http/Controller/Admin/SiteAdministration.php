<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Storage\Files\FilesCheck;

/**
 * What the administration pages ask the site: the legacy application implements it (`Idno\Legacy\LegacySiteAdministration`), so the pages' service
 * is built and tested without it.
 */
interface SiteAdministration
{
    /**
     * The address of the first content type that can be created, where the welcome page's "write your first post" link goes; '' when there is none.
     *
     * @return string The address, or an empty string when no content type can be created
     */
    public function firstComposeUrl(): string;

    /**
     * Whether the site has a mail server entered (`smtp_host`).
     *
     * @return bool True when `smtp_host` is set
     */
    public function mailIsSetUp(): bool;

    /**
     * Whether the site's events run in a worker rather than in the request.
     *
     * @return bool True when events go to the queue for a worker; false when they run in the request
     */
    public function queueIsAsynchronous(): bool;

    /**
     * The named report of the statistics page, or every report when the name is empty (the listeners of `statistics/gather` add theirs).
     *
     * @param string $report The name of the report to run; empty for every report
     * @return array<mixed> The reports' data, by report name
     */
    public function statistics(string $report): array;

    /** Lets go of the PHP session (a request that has been let in and reads nothing of it afterwards must not hold the session's lock while it waits on something slow). */
    public function releaseSession(): void;

    /**
     * The version of this release (`2.0.0`), without its build.
     *
     * @return string The version number, such as `2.0.0`
     */
    public function installedVersion(): string;

    /**
     * The build of this release.
     *
     * @return string The build identifier
     */
    public function build(): string;

    /**
     * Whether this is not a git checkout: a packaged release (it names a revision), or a copy with no `.git` in it.
     *
     * @return bool True for a packaged release or a copy without `.git`; false for a git checkout
     */
    public function isPackaged(): bool;

    /**
     * Whether the request came over HTTPS.
     *
     * @return bool True when the request used HTTPS
     */
    public function isSecure(): bool;

    /**
     * The PHP version this server runs.
     *
     * @return string The version string of the running PHP
     */
    public function phpVersion(): string;

    /**
     * Whether PHP has loaded the named extension, such as `zip`.
     *
     * @param string $extension The extension's name
     * @return bool True when the extension is loaded
     */
    public function isExtensionLoaded(string $extension): bool;

    /**
     * How many records the `config` collection holds (there should be one).
     *
     * @return int The number of records in the `config` collection
     */
    public function configRecordCount(): int;

    /**
     * The `filesystem` setting ('' when none).
     *
     * @return string The setting's value; empty when none is set
     */
    public function filesystem(): string;

    /**
     * What the server says of the configured upload folder: whether one is configured, where it resolves to (with a trailing slash; null when it
     * resolves nowhere) and whether that is a directory that can be read and written.
     *
     * @return array{configured: bool, resolved: ?string, directory: bool, readable: bool, writable: bool} What the server found about the folder
     */
    public function uploadFolder(): array;

    /**
     * Whether the site's files are in object storage (the upload path is `s3://...`), and if so whether it can be used: a real check, three requests to the
     * service (write, read, delete one small object). Null when the files are in a folder of this server. Only the diagnostics page asks it: a request that
     * serves a visitor never does.
     *
     * @return FilesCheck|null The result of the check; null when the files are in a folder of this server
     */
    public function objectStorageCheck(): ?FilesCheck;

    /**
     * The quick checks with the listeners of `diagnostics/basics` given the chance to add theirs. A listener that answers anything but a list changes nothing.
     *
     * @param array<string, mixed> $basics the basic facts shown on the information page
     *
     * @return array<string, mixed> the facts after the listeners have had their say
     */
    public function filterBasics(array $basics): array;

    /**
     * The settings the diagnostics report prints, as they are, secrets included: `config` (the stored settings) and `ini_config` (what `config.ini` and the
     * environment gave). Only the report asks for them, and it redacts them before it prints any of it.
     *
     * @return array{config: array<mixed>, ini_config: array<mixed>} The stored settings and the settings `config.ini` and the environment gave, unredacted
     */
    public function configurationForDiagnosticsReport(): array;

    /**
     * The session's data the diagnostics report prints, as it is, secrets included: only the report asks for it, and it redacts it before it prints any of it.
     *
     * @return array<mixed> The session's data, unredacted
     */
    public function sessionForDiagnosticsReport(): array;

    /**
     * The report, after the listeners of `diagnostics/report` have added their own data to it.
     *
     * @param string $report The report text so far
     * @return string The report with whatever the listeners added
     */
    public function filterDiagnosticsReport(string $report): string;

    /**
     * Whether the administrator may make the site private (the listeners of `site/walledgarden/check` decide; the answer is yes when none says no).
     *
     * @return bool True unless a listener of `site/walledgarden/check` refuses
     */
    public function canMakeSitePrivate(): bool;

    /**
     * The `hub` setting as it is stored (the form shows whether the site uses it: `Config::getHub()` is what it advertises).
     *
     * @return string The stored hub address; empty when none is set
     */
    public function storedHub(): string;

    /**
     * The id of the session the request carries, as it is: only the diagnostics report asks for it, to take it out of the text a plugin adds to the
     * report. It is printed nowhere. '' when there is no session.
     *
     * @return string The session id; empty when there is no session
     */
    public function sessionIdForDiagnosticsReport(): string;

    /**
     * Whether the site is private now (`walled_garden`).
     *
     * @return bool True when `walled_garden` is on
     */
    public function isSitePrivate(): bool;

    /**
     * Sets each of the settings it is given, in order, on the site's configuration; lets the listeners of `admin/home/save` (which take no data) change
     * it too; and stores the configuration. A setting that `config.ini` or the environment fixes is set in memory and stored, and is overridden again
     * when the configuration is loaded. True when the settings were stored.
     *
     * @param array<string, string|int|bool> $settings the values to set, by setting name
     * @return bool True when the settings were stored
     */
    public function saveSiteSettings(array $settings): bool;

    /**
     * The release's version and build (`2.0.0+2026112801`).
     *
     * @return string The version and build joined, such as `2.0.0+2026112801`
     */
    public function version(): string;
}
