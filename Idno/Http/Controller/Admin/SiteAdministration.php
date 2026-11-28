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

    /**
     * The quick checks of the diagnostics page: `status` (`Ok` or `Failure`) and a `report` of one entry for each check (the listeners of
     * `diagnostics/basics` add theirs). One of them asks GitHub for the latest build.
     *
     * @return array<string, mixed>
     */
    public function diagnosticsBasics(): array;

    /**
     * The running configuration as it is, secrets included: `config` (the settings) and `ini_config` (what `config.ini` and the environment gave). The
     * service redacts it before it prints any of it.
     *
     * @return array{config: array<mixed>, ini_config: array<mixed>}
     */
    public function runningConfiguration(): array;

    /**
     * The session's data as it is, secrets included: the service redacts it.
     *
     * @return array<mixed>
     */
    public function sessionData(): array;

    /** The report, after the listeners of `diagnostics/report` have added their own data to it. */
    public function filterDiagnosticsReport(string $report): string;

    /** The release's version and build (`2.0.0+2026112801`). */
    public function version(): string;
}
