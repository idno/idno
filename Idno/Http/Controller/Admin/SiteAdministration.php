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

    /** The newest build of Idno GitHub reports, or null when it could not be asked (this asks GitHub, once for the process). */
    public function latestBuild(): ?string;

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

    /** The release's version and build (`2.0.0+2026112801`). */
    public function version(): string;
}
