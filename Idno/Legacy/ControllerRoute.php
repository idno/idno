<?php

declare(strict_types=1);

namespace Idno\Legacy;

/**
 * What the legacy route table holds for a page that a controller serves: the pattern is registered in the table in the same place and at the same
 * moment of the boot as any legacy page's, with this class in place of a page class.
 *
 * Keeping core's registration keeps every rule the legacy router applies to the table: a plugin's `addRoute()` of the identical pattern replaces
 * this handler in place, its `hijackRoute()` moves the pattern to the front, an exact key beats every pattern, a pattern a plugin registered before
 * core's still wins and one registered after still loses, and a registration core makes later still overwrites an earlier one. The controller
 * serves the page: `LegacyRouteOverride` asks the legacy router which page it would choose for the request, and a ControllerRoute (or the
 * shell a controller's `#[SitePage(shell: true)]` names) is core's place held, so the controller serves it.
 *
 * It serves nothing of its own: it is no `Page` and has no method, so a request the legacy router dispatches to it (a method the controller does
 * not take, or a spelling Symfony's router did not match) fires Toro's `404` hook, the site's 404 page, for every method, as it did for a path with no
 * registration.
 */
final class ControllerRoute
{
}
