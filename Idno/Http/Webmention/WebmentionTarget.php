<?php

declare(strict_types=1);

namespace Idno\Http\Webmention;

/**
 * The page an address on this site is, for a webmention aimed at it: found as a GET of the address is routed (`WebmentionTargets::resolve()`): `$page` its
 * `#[SitePage]` name, `$route` the route's name and `$arguments` the route's parameters, in order. Its mention goes to the service that receives them for that
 * page (`ReceivesWebmentions`). A value object, not a service.
 */
final class WebmentionTarget
{
    /**
     * Holds the page a webmention is aimed at.
     *
     * @param string $page The page's `#[SitePage]` name
     * @param string $route The name of the route that matched the address
     * @param list<string> $arguments the route's parameters
     */
    public function __construct(
        public readonly string $page,
        public readonly string $route,
        public readonly array $arguments,
    )
    {
    }
}
