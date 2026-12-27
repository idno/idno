<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Webservice;
use IdnoPlugins\ActivityPub\RemoteActor;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\IdnoTestCase;

/**
 * Each place the site fetches a URL that a remote party supplied sends the request through the
 * client that refuses private networks on every hop (Webservice::safeSend()), never the site's own.
 * The sites whose first check (UrlValidator::isSafeUrl()) refuses the rig's own address cannot be
 * driven over HTTP, so each one's fetch is a small method that is called here on mock clients: the
 * remote client received the request, the site client none. Tests/Characterisation/RemoteFetchTest
 * proves the flows that can be driven on the rig.
 */
final class RemoteFetchCallSitesTest extends IdnoTestCase
{
    private string $previousErrorLog = '';
    private string $errorLog = '';

    /** @var list<string> "METHOD url" of what the site client was sent */
    private array $siteSeen = [];

    /** @var list<string> "METHOD url" of what the remote client was sent */
    private array $remoteSeen = [];

    /** The remote client useClients() installed, for the services that are given one */
    private ?MockHttpClient $remoteClient = null;

    /**
     * Points the error log at a temporary file and clears what the site and remote clients saw.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'idno-remote-log');
        $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
        $this->siteSeen = [];
        $this->remoteSeen = [];
        $this->forgetMentionClient();
    }

    /**
     * The webmention client a test left behind (`Webmention::$mentionClient` is static) is not the next test's.
     */
    private function forgetMentionClient(): void
    {
        (new \ReflectionProperty(\Idno\Core\Webmention::class, 'mentionClient'))->setValue(null, false);
    }

    /**
     * Removes the installed clients and puts the error log back.
     */
    protected function tearDown(): void
    {
        Webservice::useClient(null);
        $this->forgetMentionClient();
        ini_set('error_log', $this->previousErrorLog);
        @unlink($this->errorLog);
        parent::tearDown();
    }

    /**
     * Installs a site client and a remote client that both answer with $respond (given the method and
     * URL) and remember what they were sent.
     */
    private function useClients(callable $respond): void
    {
        $make = function (array &$seen) use ($respond): MockHttpClient {
            return new MockHttpClient(function (string $method, string $url) use (&$seen, $respond): MockResponse {
                $seen[] = $method . ' ' . $url;

                return $respond($method, $url);
            });
        };
        $this->remoteClient = $make($this->remoteSeen);
        Webservice::useClient($make($this->siteSeen), $this->remoteClient);
    }

    /** The Micropub service, given the remote client useClients() installed as the container gives it the site's. */
    private function micropub(): \IdnoPlugins\IndiePub\Service\Micropub
    {
        $container = \Idno\Core\Idno::container();
        $this->assertNotNull($this->remoteClient);

        return new \IdnoPlugins\IndiePub\Service\Micropub(
            $container->get(\IdnoPlugins\IndiePub\Service\Tokens::class),
            $container->get(\Idno\Core\Session::class),
            $container->get(\Idno\Core\Config::class),
            $container->get(\Idno\Core\Syndication::class),
            $container->get(\Idno\Core\EventDispatcher::class),
            $container->get(\Idno\Core\Logging::class),
            $this->remoteClient,
            $container->get(\Idno\Identity\RecordResolver::class),
        );
    }

    /**
     * Asserts that the given number of requests went through the remote client and none through the site client.
     */
    private function assertOnlyTheRemoteClientWasUsed(int $requests = 1): void
    {
        $this->assertSame([], $this->siteSeen, 'the site client was not used');
        $this->assertCount($requests, $this->remoteSeen, 'the remote client was used: ' . implode(', ', $this->remoteSeen));
    }

    /**
     * Builds a response for a web page whose head names a webmention endpoint.
     */
    private function page(string $endpoint): MockResponse
    {
        return new MockResponse(
            '<html><head><link rel="webmention" href="' . $endpoint . '"></head><body class="h-entry">x</body></html>',
            ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]
        );
    }

    public function testAFollowBookmarkletPageIsFetchedThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => new MockResponse('<div class="h-card">x</div>', ['http_code' => 200]));

        $follows = new \Idno\Legacy\LegacyFollows();

        $this->assertSame('<div class="h-card">x</div>', $follows->fetch('https://friend.example/'));
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testAFollowBookmarkletPageThatAnswersNothingIsNoPage(): void
    {
        $this->useClients(fn() => new MockResponse('', ['http_code' => 404]));

        $this->assertNull(new \Idno\Legacy\LegacyFollows()->fetch('https://friend.example/'));
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testAWebmentionsSourceIsFetchedThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => new MockResponse('<a href="https://example.test/t">t</a>', ['http_code' => 200]));

        $result = \Idno\Core\Idno::container()->get(\Idno\Legacy\LegacyWebmentionSources::class)->fetch('https://source.example/post');

        $this->assertSame(200, $result['response']);
        $this->assertSame('<a href="https://example.test/t">t</a>', $result['content']);
        $this->assertSame(['GET https://source.example/post'], $this->remoteSeen);
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testTheEndpointOfAWebmentionTargetIsDiscoveredThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => $this->page('https://target.example/endpoint'));

        $endpoint = \Idno\Core\Webmention::supportsMentions('https://target.example/page');

        $this->assertSame('https://target.example/endpoint', $endpoint);
        $this->assertSame([], $this->siteSeen, 'the site client was not used');
        $this->assertNotSame([], $this->remoteSeen, 'the remote client was used');
    }

    public function testAWebmentionIsSentThroughTheRemoteClient(): void
    {
        $page = $this->page('https://target.example/endpoint');
        $this->useClients(fn(string $method) => $method === 'POST' ? new MockResponse('', ['http_code' => 202]) : $page);

        \Idno\Core\Webmention::sendWebmentionPayload('https://me.example/post', 'https://target.example/page');

        $this->assertSame([], $this->siteSeen, 'the site client was not used');
        $this->assertContains('POST https://target.example/endpoint', $this->remoteSeen);
    }

    public function testAHomepageIconIsFetchedThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => new MockResponse('<html><body>none</body></html>', ['http_code' => 200]));

        \Idno\Core\Webmention::getIconFromURL('https://home.example/');

        $this->assertSame(['GET https://home.example/'], $this->remoteSeen);
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testAnActivityPubActorIsFetchedThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => new MockResponse('{"id":"https://remote.example/actor"}', ['http_code' => 200]));

        $result = RemoteActor::fetchDocument('https://remote.example/actor', ['Accept: application/activity+json']);

        $this->assertSame(200, $result['response']);
        $this->assertSame(['GET https://remote.example/actor'], $this->remoteSeen);
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testAMicropubMediaUrlIsFetchedThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => new MockResponse('IMAGEBYTES', ['http_code' => 200]));

        $bytes = $this->micropub()->fetchMedia('https://media.example/a.jpg');

        $this->assertSame('IMAGEBYTES', $bytes);
        $this->assertSame(['GET https://media.example/a.jpg'], $this->remoteSeen);
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testAMicropubMediaUrlThatDoesNotAnswerWithSuccessGivesNothing(): void
    {
        $this->useClients(fn() => new MockResponse('nope', ['http_code' => 404]));

        $this->assertFalse($this->micropub()->fetchMedia('https://media.example/missing.jpg'));
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    public function testAnUnfurledUrlIsFetchedThroughTheRemoteClient(): void
    {
        $this->useClients(fn() => new MockResponse(
            '<html><head><meta property="og:title" content="A page"></head><body></body></html>',
            ['http_code' => 200]
        ));

        // A literal public address: the first check resolves the host, and a literal needs no lookup.
        $unfurled = new \Idno\Entities\UnfurledUrl();
        $this->assertTrue($unfurled->unfurl('http://93.184.216.34/page'));

        $this->assertSame(['GET http://93.184.216.34/page'], $this->remoteSeen);
        $this->assertOnlyTheRemoteClientWasUsed();
    }

    /**
     * @return list<string> the temporary files Micropub makes for downloaded media
     */
    private function mediaTempFiles(): array
    {
        return glob(sys_get_temp_dir() . '/indiepub_*') ?: [];
    }

    /**
     * Runs the Micropub download of $url and returns the result, removing the file it attached.
     */
    private function uploadFromUrl(string $url): mixed
    {
        $page = $this->micropubPage();
        try {
            return $this->micropub()->attachFromAddresses($page, 'photo', [$url]);
        } finally {
            foreach ($page->files('photo') as $upload) {
                @unlink($upload->path);
            }
        }
    }

    /**
     * Builds the page context of a POST to the Micropub endpoint.
     */
    private function micropubPage(): \Idno\Http\Page\PageContext
    {
        return new \Idno\Http\Page\PageContext(
            \Symfony\Component\HttpFoundation\Request::create('/micropub/endpoint', 'POST'),
            new \Idno\Http\Page\SitePage('IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint', methods: ['POST'])
        );
    }

    public function testAFailedMicropubDownloadLeavesNoTemporaryFile(): void
    {
        $before = $this->mediaTempFiles();

        foreach ([404, 500] as $status) {
            $this->useClients(fn() => new MockResponse('nope', ['http_code' => $status]));
            $this->assertFalse($this->uploadFromUrl('http://93.184.216.34/a.jpg'), (string) $status);
        }
        $this->useClients(fn() => new MockResponse('', ['http_code' => 200]));
        $this->assertEmpty($this->uploadFromUrl('http://93.184.216.34/empty.jpg'), 'an empty body');

        $this->assertSame($before, $this->mediaTempFiles());
    }

    public function testASuccessfulMicropubDownloadMakesTheFileItReports(): void
    {
        $this->useClients(fn() => new MockResponse('IMAGEBYTES', ['http_code' => 200]));

        $page = $this->micropubPage();
        try {
            $this->assertTrue($this->micropub()->attachFromAddresses($page, 'photo', ['http://93.184.216.34/a.jpg']));
            $uploads = $page->files('photo');
            $this->assertCount(1, $uploads);
            $this->assertTrue($uploads[0]->received());
            $this->assertSame('IMAGEBYTES', file_get_contents($uploads[0]->path));
            $this->assertSame('a.jpg', $uploads[0]->name);
            $this->assertOnlyTheRemoteClientWasUsed();
        } finally {
            foreach ($page->files('photo') as $upload) {
                @unlink($upload->path);
            }
        }
    }

    // Photos fetched from addresses are copied into the site's file store when the post is saved: the temporary copies, those of a post that was saved and
    // those of one that failed after the fetch, must not pile up in the temporary directory (a member's token could fill the disk)
    public function testTheTemporaryFilesOfFetchedMediaAreRemovedOnceTheResponseIsSent(): void
    {
        $before = $this->mediaTempFiles();
        $this->useClients(fn() => new MockResponse('IMAGEBYTES', ['http_code' => 200]));

        $page = $this->micropubPage();
        $this->assertTrue($this->micropub()->attachFromAddresses($page, 'photo', ['http://93.184.216.34/a.jpg', 'http://93.184.216.34/b.jpg']));
        $paths = array_map(static fn($upload) => $upload->path, $page->files('photo'));
        $this->assertCount(2, $paths);
        $this->assertSame(2, count(array_filter($paths, 'file_exists')), 'the files exist while the post is made');

        foreach ($page->afterResponseWork() as $work) {
            $work();
        }

        $this->assertSame([], array_filter($paths, 'file_exists'));
        $this->assertSame($before, $this->mediaTempFiles());
    }

    /**
     * Sends a Micropub create of a post whose photos are given by `$count` addresses, none of which can be fetched.
     *
     * @return \IdnoPlugins\IndiePub\Service\MicropubError|null The error the create ended with; null when it did not fail
     */
    private function createWithPhotoAddresses(int $count): ?\IdnoPlugins\IndiePub\Service\MicropubError
    {
        $addresses = [];
        for ($i = 0; $i < $count; $i++) {
            $addresses[] = 'http://93.184.216.34/' . $i . '.jpg';
        }
        $request = \Symfony\Component\HttpFoundation\Request::create('/micropub/endpoint', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], (string) json_encode(['type' => ['h-entry'], 'properties' => ['content' => ['x'], 'photo' => $addresses]]));
        $page = new \Idno\Http\Page\PageContext($request, new \Idno\Http\Page\SitePage('IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint', methods: ['POST']));
        try {
            $this->micropub()->create($page, \IdnoPlugins\IndiePub\Service\MicropubRequest::from($page));
        } catch (\IdnoPlugins\IndiePub\Service\MicropubError $error) {
            return $error;
        }

        return null;
    }

    // A token must not be able to make the site fetch an unbounded list of addresses: eleven are refused before the first is fetched, ten are fetched
    public function testMoreThanTenAddressesOfFilesAreRefusedBeforeAnyIsFetched(): void
    {
        $this->useClients(fn() => new MockResponse('nope', ['http_code' => 404]));

        $error = $this->createWithPhotoAddresses(11);
        $this->assertSame(400, $error?->status);
        $this->assertSame([], $this->remoteSeen, 'nothing was fetched');

        $this->createWithPhotoAddresses(10);
        $this->assertCount(10, $this->remoteSeen, 'ten are fetched');
    }
}
