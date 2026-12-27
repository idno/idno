<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The `Link` headers every public page sends (the endpoints a page advertises, and the webmention, hub and self links the page's
 * listeners add), with a hub set and with none (a site has none until its owner chooses one). Each test has a site of its own: one of them changes the site's settings.
 * The page events are recorded as in `PageContractTest`, whose site this one is.
 */
final class PageLinkHeadersTest extends PrivateSiteTestCase
{
    private string $recordFile = '';

    /**
     * Names the file the site records its page events in, then starts the site and adds the administrator.
     */
    protected function setUp(): void
    {
        $this->recordFile = sys_get_temp_dir() . '/idno-pages-links-' . bin2hex(random_bytes(6));
        parent::setUp();
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
    }

    /**
     * Deletes the record file of page events.
     */
    protected function tearDown(): void
    {
        if ($this->recordFile !== '' && is_file($this->recordFile)) {
            unlink($this->recordFile);
        }
        parent::tearDown();
    }

    /**
     * Gives the site the environment that makes it record its page events in this test's file.
     *
     * @return array<string, string> Environment variables for the site, by name.
     */
    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_RECORD_PAGES' => $this->recordFile];
    }

    /**
     * The `Link` headers of a page as they were sent, each as `<rel> <address>` with the site's own address as `@/`.
     *
     * @param string $path The page to ask for, relative to the site's address.
     * @param bool $headOnly True to ask with HEAD, so no body comes back.
     * @param string|null $method A request method to send instead of GET, with a small form body; null for GET.
     * @return list<string> The Link headers, as `<rel> <address>`.
     */
    private function links(string $path, bool $headOnly = false, ?string $method = null): array
    {
        $lines = [];
        $ch = curl_init($this->baseUrl() . ltrim($path, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_NOBODY => $headOnly,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$lines): int {
                $lines[] = trim($line);

                return strlen($line);
            },
        ]);
        if ($method !== null) {
            curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => 'x=1']);
        }
        curl_exec($ch);
        curl_close($ch);
        $links = [];
        foreach ($lines as $line) {
            if (stripos($line, 'link:') === 0) {
                $links[] = (string) preg_replace('/^Link: <([^>]*)>; rel="([^"]*)"$/', '$2 $1', str_replace($this->baseUrl(), '@/', $line));
            }
        }

        return $links;
    }

    public function testEachPageSendsTheLinksOfItsEndpointsAndTheHubsListenersWhenTheHubIsSet(): void
    {
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->hub = "https://hub.example/websub"; $config->save(); return true;');
        $endpoints = ['authorization_endpoint @/indieauth/auth', 'token_endpoint @/indieauth/token', 'micropub @/micropub/endpoint'];
        $listeners = static fn (string $self): array => ['http://webmention.org/ @/webmention/', 'webmention @/webmention/', 'hub https://hub.example/websub', 'self @/' . $self];

        // The webmention, hub and self links follow the endpoints, once on every page (the feed used to send them twice: its own
        // page and the home page it built each fired `page/head`).
        foreach (['', 'robots.txt', 'tag/x', 'content/all', 'feed.xml', 'search/mentions.json', 'chrome/manifest.json'] as $path) {
            $this->assertSame([...$endpoints, ...$listeners($path)], $this->links($path), '/' . $path);
        }
    }

    // Catches: a site that chose no hub still advertising one, or losing its webmention endpoint with it.
    public function testASiteWithNoHubAdvertisesNoneAndStillAdvertisesItsWebmentionEndpoint(): void
    {
        $endpoints = ['authorization_endpoint @/indieauth/auth', 'token_endpoint @/indieauth/token', 'micropub @/micropub/endpoint'];
        $mentions = ['http://webmention.org/ @/webmention/', 'webmention @/webmention/'];

        foreach (['', 'feed.xml', 'robots.txt', 'tag/x', 'content/all', 'search/mentions.json', 'chrome/manifest.json'] as $path) {
            $this->assertSame([...$endpoints, ...$mentions], $this->links($path), '/' . $path);
        }
    }

    public function testEndpointsAreAdvertisedOnAPageThatIsNotFoundAndOnAHeadRequest(): void
    {
        // A client that sends HEAD, or lands on a page that is not there, still finds where to sign in and publish
        $endpoints = ['authorization_endpoint @/indieauth/auth', 'token_endpoint @/indieauth/token', 'micropub @/micropub/endpoint'];

        $this->assertSame($endpoints, $this->links('no-such-page-here'));
        $this->assertSame($endpoints, $this->links('no-such-page-here', true));
        $this->assertSame([...$endpoints, 'http://webmention.org/ @/webmention/', 'webmention @/webmention/'], $this->links('', true));
    }

    public function testEveryDiscoveryLinkIsSentOnceOnAPageThatIsBuiltTwice(): void
    {
        // A refused PATCH builds the page twice, and each build says page/ready: a Link line sent by each build would arrive twice
        $endpoints = ['authorization_endpoint @/indieauth/auth', 'token_endpoint @/indieauth/token', 'micropub @/micropub/endpoint'];

        foreach (['micropub/endpoint', 'indieauth/token', 'indieauth/approve'] as $path) {
            $this->assertSame($endpoints, $this->links($path, false, 'PATCH'), 'PATCH /' . $path);
        }
    }
}
