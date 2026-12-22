<?php

declare(strict_types=1);

namespace Idno\Legacy;

/**
 * What serves a GET of an address of the site, as `LegacyRouteLookup` found it, without a page built: a page a controller serves (`page`, the route's `route` name and
 * its `arguments`), or a controller action the route table routes to (the same, with the `class` the table chose). A value object, not a service.
 */
final class FoundRoute
{
    /**
     * @param string       $page      the `#[SitePage]` name of the page a controller serves
     * @param string       $route     the route's name
     * @param list<string> $arguments the route's path parameters (but `lead` and `slash`) in the order of the path, or the arguments the route table captured
     * @param string|null  $class     the class the route table chose, when the table routed the address
     * @param string|null  $plugin    the plugin whose route it is, when it is a plugin's
     */
    public function __construct(
        public readonly string $page,
        public readonly string $route,
        public readonly array $arguments,
        public readonly ?string $class = null,
        public readonly ?string $plugin = null,
    )
    {
    }
}
