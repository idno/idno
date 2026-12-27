<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Like;

use IdnoPlugins\Like\Service\PageTitles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * How the bookmark form finds the title of a page: only web addresses are fetched, the first title is read and decoded, and an unreachable site, a page with no title or an error page gives nothing.
 */
final class PageTitlesTest extends TestCase
{
    /**
     * An address that is not http or https is never sent to the client. Catches: a member pointing the bookmark form at `file:///etc/passwd` or a
     * script address and the site trying to fetch it.
     */
    public function testAnAddressThatIsNotHttpIsNeverFetched(): void
    {
        $requests = 0;
        $client = new MockHttpClient(static function () use (&$requests): MockResponse {
            ++$requests;

            return new MockResponse('<title>Nope</title>');
        });
        $titles = new PageTitles($client);

        foreach (['file:///etc/passwd', 'javascript:alert(1)', 'ftp://example.com/', 'not an address', ''] as $address) {
            $this->assertSame('', $titles->titleOf($address), $address);
        }
        $this->assertSame(0, $requests);
    }

    /**
     * The title is the first `<title>` of the page, its entities decoded. Catches: the bookmark form being filled with `&amp;` or `&#39;` text.
     */
    public function testTheTitleOfAPageIsReadAndDecoded(): void
    {
        $client = new MockHttpClient(new MockResponse("<html><head><title>\nTom &amp; Jerry&#39;s page</title></head></html>"));

        $this->assertSame("\nTom & Jerry's page", (new PageTitles($client))->titleOf('https://example.com/a'));
    }

    /**
     * A site that cannot be reached, or a page with no title, gives an empty title and no error. Catches: the form's request failing with a 500 page
     * when the address a member typed is down.
     */
    public function testAnUnreachableSiteOrAPageWithNoTitleGivesNothing(): void
    {
        $down = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'connection refused']));
        $this->assertSame('', (new PageTitles($down))->titleOf('https://example.com/'));

        $none = new MockHttpClient(new MockResponse('<html><body>no title</body></html>'));
        $this->assertSame('', (new PageTitles($none))->titleOf('https://example.com/'));
    }

    /**
     * The title of an error page is not offered. Catches: a bookmark being pre-filled with "404 Not Found" because the address a member typed
     * answered with an error page.
     */
    public function testTheTitleOfAnErrorPageIsIgnored(): void
    {
        $client = new MockHttpClient(new MockResponse('<title>404 Not Found</title>', ['http_code' => 404]));

        $this->assertSame('', (new PageTitles($client))->titleOf('https://example.com/missing'));
    }
}
