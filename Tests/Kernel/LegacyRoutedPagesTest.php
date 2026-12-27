<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Core\PageHandler;
use Idno\Http\ControllerAddresses;
use Idno\Http\Controller\FallbackController;
use Idno\Kernel\PluginGate;
use Idno\Legacy\LegacyRoutedPages;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tests\Fixtures\ClaimingPage;
use Tests\Fixtures\RoutedFixtureController;
use Tests\Fixtures\RoutedPlaceholder;
use Tests\Support\RoutedActions;

/** A route table that counts how many times it is walked, to show the listener asks it once. */
final class CountingRouteTable extends PageHandler
{
    public int $walks = 0;

    /** Counts a walk, then rewinds as the table does. */
    public function rewind(): void
    {
        ++$this->walks;
        parent::rewind();
    }
}

/**
 * The listener that hands a request no route took, whose entry in the route table is a page that names a controller action, to that action
 * (`LegacyRoutedPages`), and the rules that keep it honest: no routed action has a `#[Route]`, each is named by one class, the listener leaves every other
 * request alone and asks the table once, and a permalink is routed under each structure the site can be configured with.
 */
final class LegacyRoutedPagesTest extends TestCase
{
    /** A counting table with two routes: one to a page that names a controller action, one to a page that claims the request itself. */
    private function table(): CountingRouteTable
    {
        $table = new CountingRouteTable();
        $table->addRoute('/r/:id/?', RoutedPlaceholder::class);
        $table->addRoute('/claimed/:id/?', ClaimingPage::class);

        return $table;
    }

    /**
     * The listener over the table, as on a site with no plugin on: a plugin's route (the ActivityPub actor's, `/actor/<handle>`) is then no controller's
     * address, whatever plugins the rig runs.
     */
    private function listener(PageHandler $table): LegacyRoutedPages
    {
        $plugins = $this->createStub(PluginGate::class);
        $plugins->method('isEnabled')->willReturn(false);

        return new LegacyRoutedPages(Idno::container()->get('kernel'), static fn (): PageHandler => $table, new ControllerAddresses(Idno::container()->get('router'), $plugins));
    }

    /**
     * What the listener does to the request the fallback would have served.
     *
     * @param array<string, string> $server server variables to give the request, such as its headers
     */
    private function served(PageHandler $table, string $uri, string $method = 'GET', array $server = [], string $route = FallbackController::ROUTE): Request
    {
        $request = Request::create($uri, $method, [], [], [], $server);
        $request->attributes->add(['_controller' => FallbackController::class, '_route' => $route, '_route_params' => ['path' => ltrim($uri, '/')], 'path' => ltrim($uri, '/')]);
        $this->listener($table)->onRequest(new RequestEvent(Idno::container()->get('kernel'), $request, HttpKernelInterface::MAIN_REQUEST));

        return $request;
    }

    public function testNoRoutedActionHasARoute(): void
    {
        $actions = RoutedActions::actions();

        $this->assertNotSame([], $actions, 'the fixtures are found');
        foreach ($actions as $route => $action) {
            $this->assertFalse($action['hasRoute'], $route . ' (' . $action['action'] . ') has a #[Route]: the legacy table routes it');
            $this->assertTrue($action['hasPage'], $route . ' has a #[SitePage]');
        }
    }

    public function testEveryRoutedActionIsNamedByExactlyOneClass(): void
    {
        $namers = RoutedActions::namers();

        foreach (RoutedActions::actions() as $route => $action) {
            $names = array_keys(array_filter($namers, static fn (array $named): bool => $named[0] . '::' . $named[1] === $action['action']));
            $this->assertCount(1, $names, $route . ' is named by ' . json_encode($names));
        }
        $this->assertSame([RoutedFixtureController::class, 'show'], $namers[RoutedPlaceholder::class]);
    }

    public function testTheListenerRoutesTheRequestTheRouterWouldGiveToAPageThatNamesAnAction(): void
    {
        $request = $this->served($this->table(), '/r/abc');

        $this->assertSame(RoutedFixtureController::class . '::show', $request->attributes->get('_controller'));
        $this->assertSame('idno_test_routed', $request->attributes->get('_route'));
        $this->assertSame(['argument0' => 'abc'], $request->attributes->get('_route_params'));
        $this->assertSame('abc', $request->attributes->get('argument0'));
        $this->assertTrue($request->attributes->get('_idno_legacy_routed'));
        $this->assertFalse($request->attributes->get('_idno_markdown_suffix'));
        $this->assertFalse($request->attributes->has('path'), 'the fallback\'s parameter is gone');
    }

    public function testTheListenerLeavesEveryOtherRequestAlone(): void
    {
        $table = $this->table();
        $cases = [
            'a request matched to a #[Route]' => ['/r/abc', 'GET', [], 'idno_home'],
            'a legacy page' => ['/claimed/abc', 'GET', [], FallbackController::ROUTE],
            'nothing' => ['/nothing/here', 'GET', [], FallbackController::ROUTE],
            'a method the page does not allow' => ['/r/abc', 'POST', [], FallbackController::ROUTE],
            'a PUT' => ['/r/abc', 'PUT', [], FallbackController::ROUTE],
            'a POST overridden to GET' => ['/r/abc', 'POST', ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'], FallbackController::ROUTE],
        ];
        foreach ($cases as $label => [$uri, $method, $server, $route]) {
            $request = $this->served($table, $uri, $method, $server, $route);
            $this->assertSame(FallbackController::class, $request->attributes->get('_controller'), $label);
            $this->assertSame($route, $request->attributes->get('_route'), $label);
            $this->assertFalse($request->attributes->has('_idno_legacy_routed'), $label);
            $this->assertTrue($request->attributes->has('path'), $label . ': the fallback\'s parameter stays');
        }
    }

    public function testTheListenerAsksTheTableOnceAndRecordsItsChoice(): void
    {
        // (a plugin serving legacy pages takes the recorded choice, and must not walk the table again)
        $table = $this->table();
        $request = $this->served($table, '/claimed/abc');

        $this->assertSame(1, $table->walks, 'the table was walked once for the request');
        $choice = PageHandler::recordedChoice($table, $request);
        $this->assertSame(ClaimingPage::class, $choice['class'] ?? null);
        $this->assertSame(['abc'], $choice['arguments']);
        $other = Request::create('/claimed/abc', 'POST');
        $other->attributes->add($request->attributes->all());
        $this->assertNull(PageHandler::recordedChoice($table, $other), 'recorded for a GET, so not the choice of a POST');
        $this->assertSame(1, $table->walks, 'asking for the recorded choice walks nothing');
        $this->assertNull(PageHandler::recordedChoice($table, Request::create('/claimed/abc')), 'a request that nothing asked about has none');
    }

    public function testThePermalinkIsRouted(): void
    {
        $table = new PageHandler();
        $table->addRoute(Entity::getPermalinkRoute(), \Idno\Pages\Entity\View::class);

        // the address Entity::getURL() builds for an entity with this slug and creation time
        $entity = new \Idno\Entities\GenericDataItem();
        $entity->created = 1700000000;
        $entity->slug = 'hello-world';
        $path = (string) parse_url($entity->getURL(), PHP_URL_PATH);
        $this->assertSame('/' . date('Y', 1700000000) . '/hello-world', $path, 'the address the entity builds');
        $routed = PageHandler::routedFor($table, 'GET', $path);

        $this->assertSame(\Idno\Pages\Entity\View::class, $routed['class'] ?? null);
        $this->assertSame(['hello-world'], $routed['arguments'], 'the slug alone is captured');
        $this->assertNull(PageHandler::routedFor($table, 'GET', '/other/' . 'hello-world/x/y/z'));
    }

    /**
     * The profile is routed to its controller for the addresses core registers it under (its friendly content paths and the actor's address too), its form's
     * POST too, and where a plugin registers the actor's identical key (which replaces core's handler in place) the actor's address is the plugin's page and
     * no controller's.
     */
    public function testTheProfileIsRoutedAndThePluginsActorAddressIsNot(): void
    {
        $core = new PageHandler();
        $core->addRoute('/profile/([^\\/]+)/?', \Idno\Pages\User\View::class);
        $core->addRoute('/profile/([^\\/]+)/([A-Za-z\\-\\/]+)+', \Idno\Pages\User\View::class);
        $core->addRoute('/actor/([^\\/]+)/?', \Idno\Pages\User\View::class);

        foreach (['/profile/ada' => ['ada'], '/profile/ada/' => ['ada'], '/profile/ada/notes' => ['ada', 'notes'], '/profile/ada/articles/notes' => ['ada', 'articles/notes'], '/actor/ada' => ['ada']] as $path => $arguments) {
            $routed = PageHandler::routedFor($core, 'GET', $path);
            $this->assertSame(\Idno\Pages\User\View::class, $routed['class'] ?? null, $path);
            $this->assertSame($arguments, $routed['arguments'], $path);
            $request = $this->served($core, $path);
            $this->assertSame(\Idno\Http\Controller\ProfileController::class . '::view', $request->attributes->get('_controller'), $path . ' is the profile controller\'s');
            $this->assertSame('idno_profile', $request->attributes->get('_route'), $path);
        }
        // the profile form's POST is the controller's too (the page saves it behind the form token and the member's own access)
        $this->assertSame(\Idno\Http\Controller\ProfileController::class . '::view', $this->served($core, '/profile/ada', 'POST')->attributes->get('_controller'));
        $this->assertSame(FallbackController::class, $this->served($core, '/profile/ada', 'DELETE')->attributes->get('_controller'), 'a method the page does not take is the fallback\'s');

        // the profile form's address takes a GET only: a POST of it is the 404 page, not the profile's friendly content path its pattern matches
        // (catches a POST to the form's address acted on as the profile's own POST)
        $this->assertSame(FallbackController::class, $this->served($core, '/profile/ada/edit/', 'POST')->attributes->get('_controller'), 'a POST of the profile form\'s address is the fallback\'s');

        // the plugin's registration of the actor's key replaces core's handler in place: the plugin's page serves it, and the profile's own addresses are unchanged
        $plugin = new PageHandler();
        $plugin->addRoute('/profile/([^\\/]+)/?', \Idno\Pages\User\View::class);
        $plugin->addRoute('/actor/([^\\/]+)/?', \Idno\Pages\User\View::class);
        $plugin->addRoute('/actor/([^\\/]+)/?', ClaimingPage::class);
        $this->assertSame(FallbackController::class, $this->served($plugin, '/actor/ada')->attributes->get('_controller'), 'a plugin\'s page at the actor\'s address is not the profile\'s');
        $this->assertSame(\Idno\Http\Controller\ProfileController::class . '::view', $this->served($plugin, '/profile/ada')->attributes->get('_controller'));
    }
}
