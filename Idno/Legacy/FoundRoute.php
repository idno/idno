<?php

declare(strict_types=1);

namespace Idno\Legacy;

/**
 * What serves a GET of an address of the site, as `LegacyRouteLookup` found it, without a page built: a page a controller serves (`page`, the route's `route` name and
 * its `arguments`), a controller action the legacy route table routes to (the same, with the `class` the table chose), or a legacy page class (`page` is empty, the
 * `class` and its `arguments`). A value object, not a service.
 */
final class FoundRoute
{
    /**
     * @param string       $page      the `#[SitePage]` name of the page a controller serves; empty for a legacy page class
     * @param string       $route     the route's name; empty for a legacy page class
     * @param list<string> $arguments the route's path parameters (but `lead` and `slash`) in the order of the path, or the arguments the legacy table captured
     * @param string|null  $class     the legacy page class the route table chose, when the table served the address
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

    /**
     * Whether a legacy page class serves it (no controller action does).
     */
    public function isLegacyClass(): bool
    {
        return $this->page === '';
    }
}
