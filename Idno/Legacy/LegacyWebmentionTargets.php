<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Page;
use Idno\Config\BootConfig;
use Idno\Http\Webmention\ReceivedWebmention;
use Idno\Http\Webmention\ReceivesWebmentions;
use Idno\Http\Webmention\WebmentionTarget;
use Idno\Http\Webmention\WebmentionTargets;
use Idno\Core\Idno;
use Idno\Identity\SiteAddresses;
use Idno\Kernel;
use Idno\Kernel\PluginGate;
use Idno\Portability\SiteFacts;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Routing\RouterInterface;

/**
 * Finds the page of this site that an address is, for a webmention aimed at it, as a GET of the address is routed, and builds no page to do it. A target is a page
 * that takes mentions: an address whose page cannot receive one is no target, so a caller answers "no such target" before it fetches the source.
 *
 * It never builds a page class to find the target, because building one runs its constructor and its side effects, and a page with no class (a
 * controller's) could not be found that way. It asks what serves the address:
 *
 * 1. Whose address it is (`SiteAddresses`, over `TargetHosts`). An http or https address, with no user information, no control character and no dot segment, on the site's own host and no
 *    other (not its `www.` or bare counterpart; or on the host of an address in the boot setting `previous_addresses`), on the site's port (when its address names one that is not its scheme's default) or its scheme's default port; for a
 *    site in a subdirectory, under it. The scheme is not compared. An address with no host is refused. The site's address is the boot `url`; without one it is the
 *    address the site detected for itself (`SiteFacts::url()`, which can follow the request's Host header), with ONE warning a process naming the setting: the address
 *    is never matched by its path alone.
 * 2. A page a controller serves (`LegacyRouteLookup`, which the record resolver asks as well). A GET `Request::create()` for the address (the site's directory as the front controller's) is matched by Symfony's router, the
 *    router's `RequestContext` set from it and put back as it was, whatever happens; a route whose controller is a site page (`#[SitePage]`) that
 *    `LegacyRouteOverride::handsBack()` does not hand back is the page: its `#[SitePage]` name, the route's name and its path parameters (but `lead` and `slash`) in the
 *    order of the path. A route that is no site page's is no page of the site's. The page is a target only when the service tagged `idno.webmention_receiver` under its
 *    name takes mentions for that route (`ReceivesWebmentions::receivesFor()`). A plugin's route (`_idno_plugin`) whose plugin is not on (`PluginGate`) is the legacy
 *    router's, as a GET of it is: what the legacy route table serves there (3.), never the plugin's page.
 * 3. A page the legacy route table serves. `PageHandler::routedFor()` (the legacy router's own lookup) says the class and the arguments. A class that names a
 *    routed action in its own `ACTION` (`#[RoutedByLegacyTable]`) is that action's page, a target when its receiver takes the route. Any other class that is a
 *    `Page` which declares a `webmentionContent()` of its own is a LEGACY target (a plugin's page that is still a class, a subclass of a shell, a page
 *    of core that is still a class): it receives as the legacy endpoint made it receive (the class built, its `arguments` set, marked a permalink,
 *    `webmentionContent()` called), and nothing is built before it is asked to. A page that does not (the base `Page` answers false), and a placeholder, is no target.
 * 4. Otherwise nothing.
 *
 * It finds nothing when this kernel did not boot the legacy application. The legacy dispatcher, which needs it, is a service closure.
 */
final class LegacyWebmentionTargets implements WebmentionTargets
{
    private bool $warned = false;

    private readonly LegacyRouteLookup $routes;

    /**
     * @param \Closure(): LegacyDispatcher $dispatcher
     * @param \Closure(): LoggerInterface  $logger
     */
    public function __construct(
        RouterInterface $router,
        #[AutowireServiceClosure(LegacyDispatcher::class)]
        \Closure $dispatcher,
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
        private readonly BootConfig $config,
        private readonly SiteFacts $site,
        #[AutowireLocator('idno.webmention_receiver')]
        private readonly ContainerInterface $receivers,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
        PluginGate $plugins,
    )
    {
        $this->routes = new LegacyRouteLookup($router, $dispatcher, $plugins);
    }

    /**
     * The page of this site that the address is, when that page takes webmentions, or null: the address is not the site's, nothing serves it, or its page takes none.
     */
    public function resolve(string $target): ?WebmentionTarget
    {
        if (!$this->kernel->legacyBooted()) {
            return null;
        }
        $address = $this->addresses()->locateOnCurrent($target);
        if ($address === null) {
            return null;
        }
        $request = $this->routes->requestFor($address);
        if ($request === null) {
            return null;
        }

        $found = $this->routes->find($request);
        if ($found === null) {
            return null;
        }
        if (!$found->isLegacyClass()) {
            return $this->receivedBy($found->page, $found->route, $found->arguments);
        }

        return $this->legacyTarget($found);
    }

    /**
     * The page class the legacy route table serves the address with, when it is a page that takes webmentions of its own.
     */
    private function legacyTarget(FoundRoute $found): ?WebmentionTarget
    {
        $class = (string) $found->class;
        // a page that takes no webmention (the base page answers false) is no target
        if (!is_a($class, Page::class, true) || (new \ReflectionMethod($class, 'webmentionContent'))->getDeclaringClass()->getName() === Page::class) {
            return null;
        }
        $arguments = $found->arguments;

        return new WebmentionTarget($class, '', $arguments, static function (ReceivedWebmention $mention) use ($class, $arguments): bool {
            // Building the page is what the legacy router did, and its constructor makes the page the site's current page, installs its exception handler and
            // queues the headers every legacy page sends: what the request being served had made of them is put back, whatever the page does
            $site = Idno::site();
            $current = $site->currentPage();
            $handler = self::exceptionHandler();
            $built = false;
            try {
                $page = new $class();
                $built = true;
                $page->arguments = $arguments;
                $page->setPermalink();

                return (bool) $page->webmentionContent($mention->source, $mention->target, $mention->sourceResponse, $mention->sourceMf2);
            } finally {
                // (a constructor that failed after it installed its handler left that behind too)
                if (self::exceptionHandler() !== $handler) {
                    restore_exception_handler();
                }
                if ($built) {
                    $headers = new PhpHeaders();
                    foreach (['X-Powered-By', 'X-Clacks-Overhead', 'X-Idno-Build-Fingerprint'] as $name) {
                        $headers->remove($name);
                    }
                }
                if ($current instanceof Page) {
                    $site->setCurrentPage($current);
                }
            }
        });
    }

    /**
     * The process's exception handler, as it is now.
     */
    private static function exceptionHandler(): mixed
    {
        $handler = set_exception_handler(static function (): void {
        });
        restore_exception_handler();

        return $handler;
    }

    /**
     * A page a controller serves, when the service that receives its mentions takes this route.
     *
     * @param list<string> $arguments
     */
    private function receivedBy(string $page, string $route, array $arguments): ?WebmentionTarget
    {
        if (!$this->receivers->has($page)) {
            return null;
        }
        $receiver = $this->receivers->get($page);

        return $receiver instanceof ReceivesWebmentions && $receiver->receivesFor($route) ? new WebmentionTarget($page, $route, $arguments) : null;
    }

    /**
     * The site's addresses: the current one (below) and the boot setting `previous_addresses`.
     */
    private function addresses(): SiteAddresses
    {
        return SiteAddresses::fromBootConfig($this->config->all(), $this->siteAddress());
    }

    /**
     * The site's address: the boot `url`, else the address the site detected for itself (with a warning, once).
     */
    private function siteAddress(): string
    {
        $url = $this->config->get('url');
        if (is_string($url) && $url !== '') {
            return $url;
        }
        if (!$this->warned) {
            $this->warned = true;
            ($this->logger)()->warning('The url setting is not configured: webmention targets are matched against the host the site detected for itself, which can follow the request. Set url in config.ini.');
        }

        return $this->site->url();
    }
}
