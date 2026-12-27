<?php

declare(strict_types=1);

namespace IdnoPlugins\LegacyPages\Tests;

use Idno\Config\BootConfig;
use Idno\Core\Config;
use Idno\Core\PageHandler;
use IdnoPlugins\LegacyPages\Router\LegacyDispatcher;
use PHPUnit\Framework\TestCase;

/** The table the old router is given: a plugin's page in a site in a subdirectory is found under the subdirectory, and only the booted site's table is served. */
final class LegacyDispatcherTest extends TestCase
{
    /** Builds a dispatcher for a site at the given address, over the given routes or an empty table. */
    private function dispatcher(string $url, ?PageHandler $routes = null): LegacyDispatcher
    {
        $config = new Config(new BootConfig([], false));
        $config->url = $url;

        return new LegacyDispatcher($routes ?? new PageHandler(), $config);
    }

    public function testBasePathAtDomainRoot(): void
    {
        $this->assertSame('', $this->dispatcher('https://example.com/')->basePath());
    }

    public function testBasePathWithoutTrailingSlash(): void
    {
        $this->assertSame('', $this->dispatcher('https://example.com')->basePath());
    }

    public function testBasePathInSubdirectory(): void
    {
        $this->assertSame('/blog', $this->dispatcher('https://example.com/blog/')->basePath());
    }

    /** Catches: a plugin's page at the root of a site in a subdirectory that the old router cannot find. */
    public function testRoutesAreAddedUnderBasePath(): void
    {
        $routes = new PageHandler();
        $routes['/'] = 'Vendor\\Plugin\\RootPage';

        $served = $this->dispatcher('https://example.com/blog/', $routes)->routes();

        $this->assertTrue(isset($served['/blog/']));
        $this->assertSame($served['/'], $served['/blog/']);
    }

    public function testNoExtraRouteAtDomainRoot(): void
    {
        $routes = new PageHandler();
        $routes['/'] = 'Vendor\\Plugin\\RootPage';

        $served = $this->dispatcher('https://example.com/', $routes)->routes();

        $this->assertSame(['/' => 'Vendor\\Plugin\\RootPage'], iterator_to_array($served));
    }

    /** Catches: a dispatcher of a kernel that did not boot the site answering every request with a 404 instead of failing loudly. */
    public function testDispatchRefusesRoutesThatAreNotTheBootedApplications(): void
    {
        // A dispatcher from a second kernel holds that kernel's own, empty PageHandler.
        $this->expectException(\LogicException::class);

        $this->dispatcher('https://example.com/')->dispatch();
    }
}
