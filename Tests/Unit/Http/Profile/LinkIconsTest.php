<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Profile;

use Idno\Http\Controller\Profile\LinkIcons;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The icons of the websites on a member's profile, as the site fetches and keeps them.
 */
final class LinkIconsTest extends TestCase
{
    /** @var list<string> the addresses the site asked for */
    private array $asked = [];

    /**
     * A profile link shows the website's own icon (the one its home page names), and the website is asked once: the next view is the site's copy.
     */
    public function testTheIconAHomePageNamesIsFetchedOnceAndKept(): void
    {
        $png = self::png();
        $icons = $this->icons([
            'https://werd.io/' => new MockResponse('<html><head><link rel="shortcut icon" href="/static/me.png"></head></html>', ['response_headers' => ['content-type' => 'text/html']]),
            'https://werd.io/static/me.png' => new MockResponse($png),
        ]);

        $this->assertSame(['type' => 'image/png', 'bytes' => $png], $icons->icon('https://werd.io'));
        $this->assertSame(['type' => 'image/png', 'bytes' => $png], $icons->icon('https://werd.io'));
        $this->assertSame(['https://werd.io/', 'https://werd.io/static/me.png'], $this->asked, 'the second view asks the website for nothing');
    }

    /**
     * An SVG icon can carry a script, and a page that says it is a picture may not be one: neither reaches a visitor, and the site's `/favicon.ico` is used.
     */
    public function testAnSvgOrSomethingThatIsNoPictureIsNeverKept(): void
    {
        $ico = self::ico();
        $icons = $this->icons([
            'https://example.org/' => new MockResponse('<link rel="icon" href="icon.svg"><link rel="icon" type="image/png" href="https://cdn.example.org/fake.png">'),
            'https://cdn.example.org/fake.png' => new MockResponse('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            'https://example.org/favicon.ico' => new MockResponse($ico),
        ]);

        $this->assertSame('image/vnd.microsoft.icon', $icons->icon('https://example.org')['type'] ?? null);
        $this->assertNotContains('https://example.org/icon.svg', $this->asked, 'an SVG is not even fetched');
    }

    /**
     * A website with no icon, or one that cannot be reached, shows the globe, and is not asked again at the next view (a profile with a dead link would
     * otherwise make the site wait on it at every view).
     */
    public function testASiteWithNoIconIsRememberedAsHavingNone(): void
    {
        $icons = $this->icons([
            'https://gone.example/' => new MockResponse('', ['http_code' => 404]),
            'https://gone.example/favicon.ico' => new MockResponse('', ['http_code' => 404]),
        ]);

        $this->assertNull($icons->icon('https://gone.example'));
        $this->assertNull($icons->icon('https://gone.example'));
        $this->assertCount(2, $this->asked);
    }

    /**
     * A picture over the limit is not kept, whatever the server says its length is: the site's cache never holds a large file from another server.
     */
    public function testAPictureOverTheLimitIsNotKept(): void
    {
        $big = self::png() . str_repeat("\0", LinkIcons::MAX_ICON_BYTES);
        $icons = $this->icons([
            'https://big.example/' => new MockResponse('<link rel="icon" href="/big.png">'),
            'https://big.example/big.png' => new MockResponse($big),
            'https://big.example/favicon.ico' => new MockResponse('', ['http_code' => 404]),
        ]);

        $this->assertNull($icons->icon('https://big.example'));
    }

    /**
     * A large home page (most are) still gives its icon: its links are at the top, and the page is read up to the limit, whatever length it says it has.
     */
    public function testALargeHomePageStillGivesItsIcon(): void
    {
        $png = self::png();
        $page = '<html><head><link rel="icon" href="/i.png"></head><body>' . str_repeat('x', LinkIcons::MAX_PAGE_BYTES * 2) . '</body></html>';
        $icons = $this->icons([
            'https://large.example/' => new MockResponse($page, ['response_headers' => ['content-length' => (string) strlen($page)]]),
            'https://large.example/i.png' => new MockResponse($png),
        ]);

        $this->assertSame('image/png', $icons->icon('https://large.example')['type'] ?? null);
    }

    /**
     * An icon named by a relative address is found where the browser would find it; an address of another scheme is never fetched.
     */
    public function testIconAddressesAreMadeAbsoluteAsABrowserWould(): void
    {
        $this->assertSame('https://example.org/a/icon.png', LinkIcons::absolute('icon.png', 'https://example.org/a/page'));
        $this->assertSame('https://example.org/icon.png', LinkIcons::absolute('/icon.png', 'https://example.org/a/page'));
        $this->assertSame('https://cdn.example/icon.png', LinkIcons::absolute('//cdn.example/icon.png', 'https://example.org/'));
        $this->assertSame('https://example.org/a/page?v=2', LinkIcons::absolute('?v=2', 'https://example.org/a/page?v=1'));
        $this->assertSame(['https://static.example/img/icon.png'], LinkIcons::iconLinks('<base href="https://static.example/img/"><link rel="icon" href="icon.png">', 'https://example.org/'));
        $this->assertNull(LinkIcons::absolute('data:image/png;base64,AAAA', 'https://example.org/'));
        $this->assertNull(LinkIcons::absolute('javascript:alert(1)', 'https://example.org/'));
    }

    /**
     * A link icon finder whose HTTP client answers from the given responses, and records the addresses it was asked for in $asked.
     *
     * @param array<string, MockResponse> $responses by address; any other address is a 404
     */
    private function icons(array $responses): LinkIcons
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($responses): MockResponse {
            $this->asked[] = $url;

            return $responses[$url] ?? new MockResponse('', ['http_code' => 404]);
        });

        return new LinkIcons(static fn () => $client, new ArrayAdapter(), static fn () => new NullLogger());
    }

    /** A 1x1 PNG image. */
    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
    }

    /** A 1x1 icon file (ICO) that holds the PNG. */
    private static function ico(): string
    {
        // A 1x1 icon holding that PNG
        $png = self::png();

        return pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 1, 1, 0, 0, 1, 32, strlen($png), 22) . $png;
    }
}
