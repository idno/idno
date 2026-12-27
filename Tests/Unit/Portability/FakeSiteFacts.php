<?php

declare(strict_types=1);

namespace Tests\Unit\Portability;

use Idno\Portability\SiteFacts;

/**
 * SiteFacts for the unit tier: a site at https://example.test/ whose working files go to a directory the
 * test gives.
 */
final class FakeSiteFacts implements SiteFacts
{
    /**
     * Takes the working directory, the download limit and who counts as an administrator.
     *
     * @param list<string> $administrators the record ids of the members who are administrators
     */
    public function __construct(
        private readonly string $temporaryDirectory,
        private readonly int $maxDownload = 10 * 1024 * 1024,
        private readonly array $administrators = [],
    )
    {
    }

    /** The site's address, always https://example.test/. */
    public function url(): string
    {
        return 'https://example.test/';
    }

    /** The address shown to people, the same as url(). */
    public function displayUrl(): string
    {
        return 'https://example.test/';
    }

    /** The site's title, Example. */
    public function title(): string
    {
        return 'Example';
    }

    /** The site's description, a fixed sentence. */
    public function description(): string
    {
        return 'An example site';
    }

    /** The host without `www.`, example.test. */
    public function pathHost(): string
    {
        return 'example.test';
    }

    /** The host, www.example.test. */
    public function host(): string
    {
        return 'www.example.test';
    }

    /** The version, 2.0. */
    public function version(): string
    {
        return '2.0';
    }

    /** The build, a fixed date stamp. */
    public function build(): string
    {
        return '2026010100';
    }

    /** The directory the test gave for working files. */
    public function temporaryDirectory(): string
    {
        return $this->temporaryDirectory;
    }

    /** The download limit the test gave (10 MiB by default). */
    public function maxDownloadBytes(): int
    {
        return $this->maxDownload;
    }

    /** The site publishes no content types. */
    public function contentTypeClasses(): array
    {
        return [];
    }

    /** Whether the record id is one of those the test named as administrators. */
    public function isAdministrator(string $userUuid): bool
    {
        return in_array($userUuid, $this->administrators, true);
    }

    /** Does nothing: there is no site to prepare. */
    public function prepareToDraw(): void
    {
    }
}
