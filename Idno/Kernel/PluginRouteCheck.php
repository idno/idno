<?php

declare(strict_types=1);

namespace Idno\Kernel;

use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Route;

/**
 * Whether a plugin's route can be served. Symfony checks a route's address and requirements only when it compiles every route of the site
 * together, so one plugin route with a mistake (a placeholder used twice, a placeholder that starts with a digit, a requirement that is no
 * pattern) would stop every page of the site. The code check (`PluginCodeCheck`, which then leaves the plugin out with the reason) asks this of
 * each `#[Route]` attribute, and `Idno\Http\PluginRouteLoader` asks it of each route as it is imported (with its class's prefix): a plugin
 * with such a route has no routes.
 *
 * A placeholder named `_idno_plugin` is refused too: the matched address would set the mark that says whose route it is.
 *
 * Static; not a service (`CodeFingerprint::NOT_SERVICES`).
 */
final class PluginRouteCheck
{
    /** The route default that names the plugin a route belongs to. */
    public const MARK = '_idno_plugin';

    /**
     * Why the route cannot be served, or null when it can.
     */
    public static function reason(Route $route): ?string
    {
        try {
            $compiled = $route->compile();
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        foreach ([$compiled->getRegex(), $compiled->getHostRegex()] as $regex) {
            if ($regex !== null && !self::isPattern($regex)) {
                return 'a requirement of the route is not a valid regular expression.';
            }
        }
        if (in_array(self::MARK, $compiled->getVariables(), true)) {
            return 'the route has a placeholder named ' . self::MARK . ', which names the plugin a route belongs to.';
        }

        return null;
    }

    /**
     * Why the route an attribute declares cannot be served (each of its paths, alone), or null when it can, or when the attribute declares no
     * path (a class's attribute that gives only a name or defaults).
     */
    public static function reasonForAttribute(RouteAttribute $attribute): ?string
    {
        foreach ((array) ($attribute->path ?? []) as $path) {
            if (!is_string($path)) {
                continue;
            }
            $reason = self::reason(new Route($path, $attribute->defaults, $attribute->requirements, $attribute->options, $attribute->host ?? ''));
            if ($reason !== null) {
                return sprintf('the route %s cannot be served: %s', $path, $reason);
            }
        }

        return null;
    }

    private static function isPattern(string $regex): bool
    {
        // A pattern that does not compile is a warning and false; the warning is the answer, not an error of the site.
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($regex, '') !== false;
        } finally {
            restore_error_handler();
        }
    }
}
