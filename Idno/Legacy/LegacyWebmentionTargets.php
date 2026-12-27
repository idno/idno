<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Http\ControllerAddresses;
use Idno\Http\Webmention\ReceivesWebmentions;
use Idno\Http\Webmention\WebmentionTarget;
use Idno\Http\Webmention\WebmentionTargets;
use Idno\Core\PageHandler;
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
 * 2. What serves a GET of the address (`LegacyRouteLookup`, which the record resolver asks as well): a page a controller serves, or a controller action the route
 *    table routes the address to (`#[RoutedByLegacyTable]`). The page is a target only when the service tagged `idno.webmention_receiver` under its name takes
 *    mentions for that route (`ReceivesWebmentions::receivesFor()`). A plugin's route whose plugin is not on is the route table's, as a GET of it is.
 * 3. Otherwise nothing: a Page class a plugin registered in the route table receives no webmention.
 *
 * It finds nothing when this kernel did not boot the legacy application. The route table, which needs it, is a service closure.
 */
final class LegacyWebmentionTargets implements WebmentionTargets
{
    private bool $warned = false;

    private readonly LegacyRouteLookup $routes;

    /**
     * Builds the lookup of the pages a webmention can name.
     *
     * @param \Closure(): PageHandler     $routes gives the legacy route table
     * @param \Closure(): LoggerInterface $logger gives the site's logger, for the warning that no site address is set
     */
    public function __construct(
        RouterInterface $router,
        #[AutowireServiceClosure(PageHandler::class)]
        \Closure $routes,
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
        $this->routes = new LegacyRouteLookup($router, $routes, $plugins, new ControllerAddresses($router, $plugins));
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

        return $found !== null ? $this->receivedBy($found->page, $found->route, $found->arguments) : null;
    }

    /**
     * A page a controller serves, when the service that receives its mentions takes this route.
     *
     * @param list<string> $arguments the parts of the address that the route matched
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
