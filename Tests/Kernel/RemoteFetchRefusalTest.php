<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Webservice;
use IdnoPlugins\ActivityPub\RemoteActor;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tests\IdnoTestCase;

/**
 * A URL a remote party supplied that points at this machine or its private network is refused by
 * the first check (UrlValidator::isSafeUrl()) before any request is made, whichever client would
 * have made it. (What the remote client refuses at connect time, and on every redirect hop, is
 * proved in WebserviceAdapterTest and HttpClientServicesTest.) Both clients are mocks that count
 * what they are sent.
 */
final class RemoteFetchRefusalTest extends IdnoTestCase
{
    /** @var list<string> */
    private array $seen = [];

    private ?MockHttpClient $remoteClient = null;

    /** Replaces the site's HTTP clients with mock ones that record every request, and answer 200 to each. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->seen = [];
        $make = function (): MockHttpClient {
            return new MockHttpClient(function (string $method, string $url): MockResponse {
                $this->seen[] = $method . ' ' . $url;

                return new MockResponse('{"id":"x"}', ['http_code' => 200]);
            });
        };
        $this->remoteClient = $make();
        Webservice::useClient($make(), $this->remoteClient);
    }

    /** Puts the site's own HTTP clients back. */
    protected function tearDown(): void
    {
        Webservice::useClient(null);
        parent::tearDown();
    }

    /**
     * Addresses on this machine or its network that a fetch of a remote address must refuse.
     *
     * @return array<string, array{string}> The cases by name: the address.
     */
    public static function unsafeUrls(): array
    {
        return [
            'loopback'            => ['http://127.0.0.1:8089/secret'],
            'loopback IPv6'       => ['http://[::1]/secret'],
            'private 10/8'        => ['http://10.0.0.1/secret'],
            'private 192.168/16'  => ['http://192.168.1.1/secret'],
            'link-local metadata' => ['http://169.254.169.254/latest/meta-data/'],
            'file scheme'         => ['file:///etc/passwd'],
        ];
    }

    /**
     * An actor at an address on this machine is not fetched: no request is made.
     *
     * @dataProvider unsafeUrls
     */
    public function testAnActorOnThisMachineIsNotFetched(string $url): void
    {
        $this->assertFalse(RemoteActor::fetch($url));
        $this->assertSame([], $this->seen);
    }

    /**
     * A link to an address on this machine is not unfurled: no request is made.
     *
     * @dataProvider unsafeUrls
     */
    public function testALinkOnThisMachineIsNotUnfurled(string $url): void
    {
        $this->assertFalse((new \Idno\Entities\UnfurledUrl())->unfurl($url));
        $this->assertSame([], $this->seen);
    }

    /**
     * A file a Micropub request names at an address on this machine is not downloaded and not attached: no request is made.
     *
     * @dataProvider unsafeUrls
     */
    public function testAMicropubFileOnThisMachineIsNotDownloaded(string $url): void
    {
        $page = new \Idno\Http\Page\PageContext(
            \Symfony\Component\HttpFoundation\Request::create('/micropub/endpoint', 'POST'),
            new \Idno\Http\Page\SitePage('IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint', methods: ['POST'])
        );
        $files = $_FILES;
        $_FILES = [];
        try {
            $container = \Idno\Core\Idno::container();
            $micropub = new \IdnoPlugins\IndiePub\Service\Micropub(
                $container->get(\IdnoPlugins\IndiePub\Service\Tokens::class),
                $container->get(\Idno\Core\Session::class),
                $container->get(\Idno\Core\Config::class),
                $container->get(\Idno\Core\Syndication::class),
                $container->get(\Idno\Core\EventDispatcher::class),
                $container->get(\Idno\Core\Logging::class),
                $this->remoteClient,
                $container->get(\Idno\Identity\RecordResolver::class),
            );
            $result = $micropub->attachFromAddresses($page, 'photo', [$url]);

            $this->assertEmpty($result);
            $this->assertSame([], $page->files('photo'));
            $this->assertSame([], $this->seen);
        } finally {
            $_FILES = $files;
        }
    }
}
