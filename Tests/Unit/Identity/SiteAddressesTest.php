<?php

declare(strict_types=1);

namespace Tests\Unit\Identity;

use Idno\Identity\SiteAddresses;
use PHPUnit\Framework\TestCase;

/** What counts as the site's own address: the path it is served from, and the old addresses it answers for. */
final class SiteAddressesTest extends TestCase
{
    /** Catches: a link to another page of the same host being taken for one of the site's posts (`/blogger/` for a site served from `/blog/`), or a site's own pages not counting as its own. */
    public function testAnAddressUnderTheSitePathIsOursAndOneBesideItIsNot(): void
    {
        $site = new SiteAddresses('https://example.com/blog/', []);

        $this->assertSame('/view/abc', $site->pathOn('https://example.com/blog/view/abc'));
        $this->assertSame('/view/abc', $site->pathOn('http://EXAMPLE.com/blog/view/abc'), 'either scheme, any letter case of the host');
        $this->assertSame('/', $site->pathOn('https://example.com/blog/'));
        $this->assertNull($site->pathOn('https://example.com/blogger/view/abc'));
        $this->assertNull($site->pathOn('https://example.com/view/abc'));
        $this->assertNull($site->pathOn('https://www.example.com/blog/view/abc'), 'www. is another host');
        $this->assertNull($site->pathOn('https://elsewhere.example/blog/view/abc'));
    }

    /** Catches: a moved site's old addresses not counting as the site's, in either scheme, once they are named in previous_addresses. */
    public function testPreviousAddressesAreTheSitesToo(): void
    {
        $site = SiteAddresses::fromBootConfig(['previous_addresses' => ' https://old.example/ , http://older.example/blog '], 'https://new.example/');

        $this->assertSame(['https://new.example/', 'https://old.example/', 'http://older.example/blog/'], $site->all());
        $this->assertSame('/2026/a-note', $site->pathOn('http://old.example/2026/a-note'));
        $this->assertSame('/s/abc', $site->pathOn('https://older.example/blog/s/abc'));
        $this->assertNull($site->pathOn('https://older.example/s/abc'));
        $this->assertSame(['https://old.example/'], SiteAddresses::previousFromConfig(['previous_addresses' => ['https://old.example', 'https://old.example/']]));
        $this->assertSame([], SiteAddresses::previousFromConfig([]));
    }

    /**
     * Catches: a mistyped previous_addresses entry being ignored, so links to the old address silently stop working, or one that names another site's page being trusted.
     *
     * @dataProvider invalidEntries
     */
    public function testAnInvalidPreviousAddressIsRefused(mixed $entry): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('previous_addresses');

        SiteAddresses::fromBootConfig(['previous_addresses' => ['https://old.example/', $entry]], 'https://new.example/');
    }

    /**
     * Entries that must be refused.
     *
     * @return array<string, array{mixed}> Entries that are not valid former addresses of the site, each named for what is wrong with it.
     */
    public static function invalidEntries(): array
    {
        return [
            'no scheme' => ['old.example/'],
            'another scheme' => ['ftp://old.example/'],
            'user information' => ['https://user@old.example/'],
            'a query' => ['https://old.example/?a=b'],
            'a dot segment' => ['https://old.example/a/../b/'],
            'a space' => ['https://old.example/a b/'],
            'not text' => [42],
        ];
    }

    public function testASettingThatIsNotAListOrTextIsRefusedWithoutEchoingControlCharacters(): void
    {
        try {
            SiteAddresses::previousFromConfig(['previous_addresses' => ["https://old.example/\n" . str_repeat('x', 200)]]);
            $this->fail('the entry was accepted');
        } catch (\LogicException $e) {
            $this->assertStringNotContainsString("\n", $e->getMessage());
            $this->assertLessThan(300, strlen($e->getMessage()));
        }
    }
}
