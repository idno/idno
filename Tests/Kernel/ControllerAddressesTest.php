<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Http\ControllerAddresses;
use Idno\Kernel\PluginGate;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

/**
 * Whether a controller's route takes a request's address in some method (`ControllerAddresses`), which keeps the route table's broad patterns (the
 * profile's friendly content path, a 1.x plugin's catch-all) off the addresses the site's pages serve.
 */
final class ControllerAddressesTest extends TestCase
{
    /**
     * The controller addresses the router gives, with a stand-in for the plugin switch.
     *
     * @param list<string> $enabled the plugins that are on
     */
    private function addresses(array $enabled = []): ControllerAddresses
    {
        $plugins = $this->createStub(PluginGate::class);
        $plugins->method('isEnabled')->willReturnCallback(static fn (string $plugin): bool => in_array($plugin, $enabled, true));

        return new ControllerAddresses(Idno::container()->get('router'), $plugins);
    }

    /** A request for the path as a browser sends it (Request::create() reads a leading `//` as a host). */
    private static function request(string $path, string $method): Request
    {
        return new Request([], [], [], [], [], ['REQUEST_URI' => $path, 'REQUEST_METHOD' => $method, 'HTTP_HOST' => 'localhost', 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/srv/index.php']);
    }

    /**
     * Catches: a POST of the profile form's address written with a doubled or a missing trailing slash reaching the profile's pattern in the route table
     * (another page) where a GET of the same spelling is the form's, or the site's 404 page.
     */
    public function testEverySpellingTheRouteTableResolvesIsAskedOfTheRouter(): void
    {
        $addresses = $this->addresses();
        foreach (['/profile/ada/edit', '/profile/ada/edit/', '/profile/ada/edit//', '//profile/ada/edit', '/profile//ada/edit', '/profile/%61da/edit'] as $path) {
            $this->assertTrue($addresses->takenByAController(self::request($path, 'POST')), $path);
        }
        $this->assertFalse($addresses->takenByAController(self::request('/profile/ada/edit/more', 'POST')), 'another address');
    }

    /**
     * Catches: a plugin's address (the ActivityPub actor, a member's portfolios) kept from the route table while the plugin is off, or left to the table
     * in a spelling with a doubled trailing slash while it is on.
     */
    public function testAPluginsAddressIsAControllersOnlyWhileThePluginIsOn(): void
    {
        foreach ([['ActivityPub', '/actor/ada//'], ['Portfolios', '/profile/ada/portfolios//']] as [$plugin, $path]) {
            $this->assertTrue($this->addresses([$plugin])->takenByAController(self::request($path, 'POST')), "$path with $plugin on");
            $this->assertFalse($this->addresses()->takenByAController(self::request($path, 'POST')), "$path with $plugin off");
        }
    }

    /** Catches: the check leaving the router's context set to the request it asked about, which changes the addresses the site writes afterwards. */
    public function testTheRoutersContextIsPutBack(): void
    {
        /** @var RouterInterface $router */
        $router = Idno::container()->get('router');
        $before = clone $router->getContext();

        $this->addresses()->takenByAController(Request::create('https://elsewhere.example:8443/profile/ada/edit//?x=1', 'DELETE'));

        $this->assertEquals($before, $router->getContext());
    }
}
