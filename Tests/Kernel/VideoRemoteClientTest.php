<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Kernel;
use IdnoPlugins\Video\Service\OpenVideo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;

/**
 * The Video plugin asks hosts that a member names, so what it asks them with must be the client that refuses private networks.
 */
final class VideoRemoteClientTest extends TestCase
{
    // Catches: OpenVideo being given the site's plain client (an argument renamed, or wired by hand), so that a member's PeerTube address on an internal host
    // name, which passes the address checks, makes the site fetch from its own network.
    public function testTheServiceThatAsksAMembersHostIsGivenTheClientThatRefusesPrivateNetworks(): void
    {
        $previous = $_SERVER['IDNO_CACHE_DIR'] ?? null;
        $cache = sys_get_temp_dir() . '/idno-test-cache-' . bin2hex(random_bytes(6));
        $_SERVER['IDNO_CACHE_DIR'] = $cache;
        $kernel = new Kernel('prod', false, bootLegacy: false);
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $service = $container->get(OpenVideo::class);
            $this->assertInstanceOf(OpenVideo::class, $service);

            $given = (new \ReflectionProperty(OpenVideo::class, 'remoteClient'))->getValue($service);
            $this->assertInstanceOf(NoPrivateNetworkHttpClient::class, $given, 'the client OpenVideo asks with refuses private addresses');
            $this->assertNotSame($container->get('idno.http_client'), $given, 'it is not the site\'s own client');
        } finally {
            $kernel->shutdown();
            if ($previous === null) {
                unset($_SERVER['IDNO_CACHE_DIR']);
            } else {
                $_SERVER['IDNO_CACHE_DIR'] = $previous;
            }
            exec('rm -rf ' . escapeshellarg($cache));
        }
    }
}
