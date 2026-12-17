<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Core\PageHandler;
use Idno\Http\Page\SitePage;
use Idno\Legacy\ControllerRoute;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tests\Fixtures\ClaimingPage;
use Tests\Fixtures\ReplacedPage;
use Tests\Fixtures\SitePageFixtureController;
use Tests\Support\RoutedActions;

/** A controller whose shell is a Markdown permalink and that does not say it is one (not routed: the convention's check is proven on it) */
#[SitePage(name: ReplacedPage::class, shell: true)]
final class UnmarkedShellController
{
    public function page(): void
    {
    }
}

#[SitePage(name: 'Fixture\\Moved')]
final class MovedController
{
    public function page(): void
    {
    }
}

/**
 * The legacy route table is exactly what it was before any page moved to a controller: core registers a moved page's pattern where and when it always
 * did, with a placeholder (`ControllerRoute`) in place of the class that was deleted (a kept shell is still registered under its own class), so the
 * legacy router's own rules decide what a plugin's registration does to it. This checks the booted site's real table (core and the plugins the rig enables,
 * Styles, StandardSiteSync and HomepageTypes not among them) against `fixtures/core-routes.php`, the WHOLE core table as it was at commit 69af0d425 (every key core and the
 * components it builds register, in order, with a marker where the plugins' routes are registered): each key is still there, in that order, on the same side of
 * the marker (a kept legacy page, a shell and a placeholder all count as the key being there), so a page that moves cannot drop its registration or register it
 * on the wrong side of the plugins, whichever component registered it. And for every site page route, from the registrations alone (a route declares no
 * patterns): when a pattern of the snapshot, or a placeholder or shell of the table, matches a sample path of the route, the legacy router's choice for that
 * path is the placeholder or the route's own shell (`#[SitePage(shell: true)]`: its `name`), under a key core registered; so a route whose path core's
 * pattern matches must have its placeholder or shell registered.
 */
final class SitePageClaimsTest extends TestCase
{
    /** The route a fixture registers when the plugins have loaded (the first thing registered after the plugins' own pages): the boundary of plugin time */
    private const PLUGIN_TIME = '/_test/site-page/draw-legacy/?';

    private const MARKER = '@plugins';

    /**
     * @return array{routes: list<string>, omitted: array<string, string>}
     */
    private static function snapshot(): array
    {
        return require __DIR__ . '/fixtures/core-routes.php';
    }

    /**
     * The snapshot's keys as the table keys them in this site (the permalink route of its configuration), the marker kept.
     *
     * @return list<string>
     */
    private static function expectedKeys(): array
    {
        $permalink = \Idno\Common\Entity::getPermalinkRoute();

        return array_map(static fn (string $key): string => $key === self::MARKER ? $key : self::keyOf(str_replace('{permalink}', $permalink, $key)), self::snapshot()['routes']);
    }

    /**
     * A path the route matches, as the legacy router is asked about it (the controller's `{lead}` and `{slash}` empty): its fixed path, and for each
     * parameter the first sample its requirement accepts. Null when none does.
     */
    private static function sampleOf(Route $route): ?string
    {
        foreach (['abc', '1', 'abc-1', 'a1b2', str_repeat('a', 24), str_repeat('a', 32), 'x.y'] as $value) {
            $path = strtr($route->getPath(), ['{lead}' => '', '{slash}' => '']);
            $path = (string) preg_replace('/\{[A-Za-z_]+\}/', $value, $path);
            if (preg_match($route->compile()->getRegex(), $path) === 1) {
                return $path;
            }
        }

        return null;
    }

    private static function keyOf(string $pattern): string
    {
        return strtr($pattern, (new PageHandler())->routeTokens());
    }

    /**
     * @return list<string> the keys of a table, in order
     */
    private static function keysOf(PageHandler $table): array
    {
        $keys = [];
        foreach ($table as $key => $handler) {
            $keys[] = (string) $key;
        }

        return $keys;
    }

    /**
     * The key the legacy router chooses for a path: Toro's algorithm (an exact key first, then the patterns in order), which `PageHandler::handlerFor()` answers
     * with the handler only. (`testTheChosenKeyIsTheOneHandlerForChooses` pins that the two agree.)
     */
    private static function chosenKey(PageHandler $table, string $path): ?string
    {
        if (isset($table[$path])) {
            return $path;
        }
        foreach ($table as $pattern => $handler) {
            if (preg_match('#^/?' . strtr((string) $pattern, [':string' => '([a-zA-Z]+)', ':number' => '([0-9]+)', ':alpha' => '([a-zA-Z0-9-_]+)']) . '/?$#', $path) === 1) {
                return (string) $pattern;
            }
        }

        return null;
    }

    /**
     * The snapshot held against a table's keys: every snapshot key is registered, on the side of the marker it was on, in the order it was.
     *
     * @param list<string> $tableKeys the keys of the table, in order
     * @param list<string> $expected  the snapshot's keys as the table keys them, with the marker (`@plugins`) where the plugins' routes are registered
     *
     * @return list<string>
     */
    public static function snapshotViolations(array $tableKeys, array $expected, string $markerKey): array
    {
        $found = [];
        $keys = array_values(array_filter($expected, static fn (string $key): bool => $key !== self::MARKER));
        $markerAt = array_search($markerKey, $tableKeys, true);
        if ($markerAt === false) {
            $found[] = 'the boundary of plugin time (' . $markerKey . ') is not registered';
        }
        $snapshotMarker = array_search(self::MARKER, $expected, true);
        foreach ($keys as $key) {
            $position = array_search($key, $tableKeys, true);
            if ($position === false) {
                $found[] = $key . ' is not registered: core registers it, and a page that moved keeps its registration (a placeholder, or its shell) where it was';
                continue;
            }
            if ($markerAt !== false) {
                $expectedAfter = array_search($key, $expected, true) > $snapshotMarker;
                if ($expectedAfter !== ($position > $markerAt)) {
                    $found[] = $key . ' is registered ' . ($position > $markerAt ? 'after' : 'before') . ' the plugins\' routes, and core registered it ' . ($expectedAfter ? 'after' : 'before');
                }
            }
        }
        if ($found === []) {
            $core = array_values(array_filter($tableKeys, static fn (string $key): bool => $key === $markerKey || in_array($key, $keys, true)));
            $want = array_map(static fn (string $key): string => $key === self::MARKER ? $markerKey : $key, $expected);
            if ($core !== $want) {
                $at = 0;
                while (isset($core[$at], $want[$at]) && $core[$at] === $want[$at]) {
                    ++$at;
                }
                $found[] = 'the order of core\'s registrations changed: at position ' . $at . ' the table has ' . ($core[$at] ?? 'nothing') . ' where core registered ' . ($want[$at] ?? 'nothing');
            }
        }

        return $found;
    }

    /**
     * The one allowance a bundled plugin has: a route (by its exact path pattern) whose addresses a core catch-all also matches, and that the plugin
     * registers ahead of it with `reserveForController()`, so the catch-all (which reads the rest of a member's profile address as kinds of post) does not
     * answer them. Each entry names the core keys (as the snapshot writes them) the route may be chosen ahead of. A route that is not listed here is held
     * to core's registrations whatever plugin it is of; a listed one must still be chosen as its own placeholder or shell, and the key it may precede must
     * really match its path (an entry that no longer shadows anything fails, so the list does not outlive its need).
     *
     * @var array<string, list<string>>
     */
    public const PLUGIN_MAY_PRECEDE = [
        '/{lead}profile/{handle}/portfolios{slash}' => ['/profile/([^\\/]+)/([A-Za-z\\-\\/]+)+'],
        '/{lead}profile/{handle}/portfolio/{key}{slash}' => ['/profile/([^\\/]+)/([A-Za-z\\-\\/]+)+'],
    ];

    /**
     * Whether the plugin a controller belongs to is off on this site: such a plugin serves none of its routes, so the registrations its pages need are not
     * in the table (only what does not depend on the plugin being on is checked for its routes).
     */
    private static function pluginIsOff(mixed $controller): bool
    {
        return is_string($controller) && preg_match('/^IdnoPlugins\\\\([A-Za-z0-9]+)\\\\/', $controller, $plugin) === 1 && Idno::site()->plugins()->get($plugin[1]) === false;
    }

    /**
     * @param list<string>                $expected   the snapshot's keys (as the table keys them) with the marker
     * @param array<string, list<string>> $mayPrecede route path => the core keys a plugin's reservation may be chosen ahead of (`PLUGIN_MAY_PRECEDE`)
     * @param \Closure|null               $pluginOff  (controller) => whether its plugin is off; the site's plugin list by default
     *
     * @return list<string> what is wrong with the site page routes, given the legacy router's table
     */
    public static function violations(RouteCollection $routes, PageHandler $table, array $expected, array $mayPrecede = self::PLUGIN_MAY_PRECEDE, ?\Closure $pluginOff = null): array
    {
        $core = array_values(array_filter($expected, static fn (string $key): bool => $key !== self::MARKER));
        $found = [];
        foreach ($routes as $name => $route) {
            $controller = $route->getDefault('_controller');
            $page = is_string($controller) || is_array($controller) ? SitePage::of($controller) : null;
            if ($page === null) {
                continue;
            }
            if ($page->shell && is_a($page->name, \Idno\Common\MarkdownPermalink::class, true) && !$page->markdownPermalink) {
                $found[] = $name . ': its shell ' . $page->name . ' is a Markdown permalink, and it does not say it is one (markdownPermalink)';
            }
            $sample = self::sampleOf($route);
            if ($sample === null) {
                $found[] = $name . ': no sample path matches the route, so the legacy router was not asked about it';
                continue;
            }
            // A plugin that is off serves none of its routes, so the registrations its pages need are not in the table: nothing more to check
            if ($pluginOff !== null ? $pluginOff($controller) : self::pluginIsOff($controller)) {
                continue;
            }
            // Its own: the placeholder, and its shell when it has one. Derived from the attribute's name, never from a list of patterns.
            $own = [strtolower(ControllerRoute::class)];
            if ($page->shell) {
                $own[] = strtolower(ltrim($page->name, '\\'));
            }
            $coreKeys = array_values(array_filter($core, static fn (string $key): bool => PageHandler::handlerFor([$key => 'x'], $sample) !== null));
            $held = false;
            foreach ($table as $key => $handler) {
                $held = $held || (in_array(strtolower(ltrim((string) $handler, '\\')), $own, true) && PageHandler::handlerFor([(string) $key => 'x'], $sample) !== null);
            }
            if ($coreKeys === [] && !$held) {
                // an address the site never had a page for, and no placeholder or shell claims it: nothing of core's to hold
                continue;
            }
            if (!$held) {
                $found[] = $name . ': core\'s pattern ' . $coreKeys[0] . ' matches ' . $sample . ', a path the route serves, and no placeholder or shell of the route is registered for it';
                continue;
            }
            $chosenKey = self::chosenKey($table, $sample);
            $chosen = $chosenKey === null ? null : ltrim((string) $table[$chosenKey], '\\');
            if ($chosen === null || !in_array(strtolower($chosen), $own, true)) {
                $found[] = $name . ': the legacy router chooses ' . ($chosen ?? 'no page') . ' under ' . ($chosenKey ?? 'no pattern') . ' for ' . $sample . ', not the route\'s placeholder or shell';
            } elseif ($coreKeys !== [] && !in_array($chosenKey, $core, true)) {
                // Only a listed route may be chosen ahead of core's catch-all, and only of the keys listed for it, every one of which must still match its path
                $allowed = array_map(static fn (string $key): string => self::keyOf(str_replace('{permalink}', \Idno\Common\Entity::getPermalinkRoute(), $key)), $mayPrecede[$route->getPath()] ?? []);
                if ($allowed === [] || array_diff($coreKeys, $allowed) !== []) {
                    $found[] = $name . ': the legacy router chooses ' . $chosen . ' under ' . $chosenKey . ' for ' . $sample . ', which is not one of the registrations core made before any page moved (fixtures/core-routes.php)';
                } elseif (array_diff($allowed, $coreKeys) !== []) {
                    $found[] = $name . ': it is allowed to precede ' . implode(', ', array_diff($allowed, $coreKeys)) . ', which does not match ' . $sample . ': drop it from PLUGIN_MAY_PRECEDE';
                }
            }
        }

        return array_values(array_unique($found));
    }

    private static function fixtureRoutes(): RouteCollection
    {
        $routes = new RouteCollection();
        $routes->add('claimable', new Route('/{lead}_test/claimable{slash}', ['_controller' => SitePageFixtureController::class . '::claimable', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?']));
        $routes->add('markdown', new Route('/{lead}_test/markdown/{name}{slash}', ['_controller' => SitePageFixtureController::class . '::markdown', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?', 'name' => '[^/]+']));

        return $routes;
    }

    private static function fixtureTable(): PageHandler
    {
        $table = new PageHandler();
        $table->addRoute('/_test/claimable/?', ReplacedPage::class);
        $table->addRoute('/_test/markdown/([^/]+)/?', ControllerRoute::class);

        return $table;
    }

    /**
     * @return list<string> a small snapshot: early keys, the marker, one late key
     */
    private static function smallSnapshot(): array
    {
        return ['/early/?', '/feed\.xml', self::MARKER, '/late/?'];
    }

    /**
     * The core keys (as the snapshot writes them, `{permalink}` for the permalink route) each legacy class that a routed action names must hold: the keys of
     * the class it replaces at the snapshot's commit (for a placeholder), or that it held there (for a kept shell). Listed for the pages that are
     * named, or will be, by an action; a class that names a routed action and is not here fails.
     *
     * @var array<class-string, list<string>>
     */
    private const ROUTED_KEYS = [
        \Idno\Legacy\Placeholder\AnnotationView::class => ['/view/([A-Za-z0-9\\-]+)/annotations/([A-Za-z0-9\\-]+)?', '{permalink}/annotations/([A-Za-z0-9\\-]+)?'],
        \Idno\Legacy\Placeholder\AnnotationDelete::class => ['{permalink}/annotations/([A-Za-z0-9\\-]+)/delete/?', '{permalink}/annotation/delete/?'],
        \Idno\Pages\Entity\View::class => ['/view/([A-Za-z0-9\\-]+)/?', '{permalink}/?'],
        \Idno\Legacy\Placeholder\PermalinkOtherLayout::class => ['/[0-9]{4}/[0-9]{2}/([^/.]+)/?', '/[0-9]{4}/[0-9]{2}/[0-9]{2}/([^/.]+)/?'],
        \Idno\Legacy\Placeholder\AnnotationOtherLayout::class => ['/[0-9]{4}/[0-9]{2}/([^/.]+)/annotations/([A-Za-z0-9\\-]+)?', '/[0-9]{4}/[0-9]{2}/[0-9]{2}/([^/.]+)/annotations/([A-Za-z0-9\\-]+)?'],
        \Idno\Pages\User\View::class => ['/profile/([^\\/]+)/?', '/profile/([^\\/]+)/([A-Za-z\\-\\/]+)+'],
        // (core registers no address of a content type's form or delete: the content types' plugins do, KNOWN_PLUGIN_KEYS)
        \Idno\Legacy\Placeholder\ContentEdit::class => [],
        \Idno\Legacy\Placeholder\ContentDelete::class => [],
    ];

    /**
     * The keys outside core's that a class is registered under, and why (the bundled plugins that register a core page for the address of a content type
     * of their own): the registrations of the same class that are allowed beyond `ROUTED_KEYS`. Each is pinned against the booted table, so a plugin that
     * adds or drops one changes this list.
     *
     * @var array<class-string, array<string, string>>
     */
    private const KNOWN_PLUGIN_KEYS = [
        \Idno\Pages\Entity\View::class => [
            '/entry/([A-Za-z0-9\\-]+)/.*' => 'IdnoPlugins\Text: the address of an article',
            '/bookmark/([A-Za-z0-9\\-]+)/.*' => 'IdnoPlugins\Like: the address of a bookmark',
            '/event/([A-Za-z0-9\\-]+)/.*' => 'IdnoPlugins\Event: the address of an event',
            '/rsvp/([A-Za-z0-9\\-]+)/.*' => 'IdnoPlugins\Event: the address of an RSVP',
        ],
        \Idno\Legacy\Placeholder\ContentEdit::class => [
            '/status/edit/?' => 'IdnoPlugins\Status: the form of a new status update',
            '/status/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Status: the form of a stored status update',
            '/reply/edit/?' => 'IdnoPlugins\Status: the form of a new status update, at the address a reply had',
            '/reply/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Status: the form of a stored reply, which is a status update',
            '/entry/edit/?' => 'IdnoPlugins\Text: the form of a new article',
            '/entry/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Text: the form of a stored article',
            '/photo/edit/?' => 'IdnoPlugins\Photo: the form of a new photo',
            '/photo/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Photo: the form of a stored photo',
            '/media/edit/?' => 'IdnoPlugins\Media: the form of a new audio or video post',
            '/media/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Media: the form of a stored audio or video post',
            '/like/edit/?' => 'IdnoPlugins\Like: the form of a new bookmark',
            '/like/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Like: the form of a stored bookmark',
            '/checkin/edit/?' => 'IdnoPlugins\Checkin: the form of a new check-in',
            '/checkin/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Checkin: the form of a stored check-in',
            '/event/edit/?' => 'IdnoPlugins\Event: the form of a new event',
            '/event/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Event: the form of a stored event',
            '/rsvp/edit/?' => 'IdnoPlugins\Event: the form of a new RSVP',
            '/rsvp/edit/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Event: the form of a stored RSVP',
        ],
        \Idno\Legacy\Placeholder\ContentDelete::class => [
            '/status/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Status: the delete of a status update',
            '/reply/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Status: the delete of a stored reply',
            '/entry/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Text: the delete of an article',
            '/photo/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Photo: the delete of a photo',
            '/media/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Media: the delete of an audio or video post',
            '/like/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Like: the delete of a bookmark',
            '/checkin/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Checkin: the delete of a check-in',
            '/event/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Event: the delete of an event',
            '/rsvp/delete/([A-Za-z0-9\\-]+)/?' => 'IdnoPlugins\Event: the delete of an RSVP',
        ],
        // (core registers `/actor/...` for the profile page too: in a site with the ActivityPub plugin enabled that plugin replaces the handler of the key in place, so
        // the key is not the profile's there; it is listed so that a site without the plugin, which holds it, is not a violation either: see OPTIONAL_KNOWN_KEYS)
        \Idno\Pages\User\View::class => [
            '/actor/([^\\/]+)/?' => 'IdnoPlugins\ActivityPub replaces the handler of core\'s key for an actor address, in place, when it is enabled',
        ],
    ];

    /**
     * The known keys that a site need not hold, because the plugin that takes them is not always enabled.
     *
     * @var array<class-string, list<string>>
     */
    private const OPTIONAL_KNOWN_KEYS = [
        \Idno\Pages\User\View::class => ['/actor/([^\\/]+)/?'],
    ];

    /**
     * What is wrong with the registrations of the classes that name a routed action: a namer with no listed keys; one registered under no key at all; a key it
     * must hold (`$required`, as the table keys it) that holds another page, or none; and a registration of it under a key that is neither one of those nor a
     * known registration of a plugin (`$known`, key => reason).
     *
     * @param iterable                           $table    pattern => handler, the legacy route table
     * @param list<class-string>                 $namers   the classes that name a routed action
     * @param array<class-string, list<string>>  $required the keys each must hold, as the table keys them
     * @param array<class-string, array<string, string>> $known the keys outside core's it may also be registered under, with the reason
     *
     * @return list<string>
     */
    public static function routedViolations(iterable $table, array $namers, array $required, array $known): array
    {
        $found = [];
        $held = [];
        $handlers = [];
        foreach ($table as $key => $handler) {
            $handlers[(string) $key] = strtolower(ltrim((string) $handler, '\\'));
            $held[$handlers[(string) $key]][] = (string) $key;
        }
        foreach ($namers as $class) {
            $name = strtolower(ltrim($class, '\\'));
            if (!isset($required[$class])) {
                $found[] = $class . ' names a routed action and has no listed core keys (ROUTED_KEYS)';
                continue;
            }
            if (!isset($held[$name])) {
                $found[] = $class . ' is registered under no key: the legacy router would never choose it';
            }
            foreach ($required[$class] as $key) {
                if (!isset($handlers[$key])) {
                    $found[] = $class . ' does not hold ' . $key . ', which core registered for it, and nothing is registered there';
                } elseif ($handlers[$key] !== $name) {
                    $found[] = $class . ' does not hold ' . $key . ', which core registered for it: it is ' . $handlers[$key];
                }
            }
            foreach ($held[$name] ?? [] as $key) {
                if (!in_array($key, $required[$class], true) && !isset($known[$class][$key])) {
                    $found[] = $class . ' is registered under ' . $key . ', which is neither one of core\'s keys for it nor a known registration of a plugin (KNOWN_PLUGIN_KEYS)';
                }
            }
        }

        return $found;
    }

    /**
     * @param array<class-string, list<string>> $keys as the snapshot writes them
     *
     * @return array<class-string, list<string>> as the table keys them in this site
     */
    private static function tableKeys(array $keys): array
    {
        $permalink = \Idno\Common\Entity::getPermalinkRoute();

        return array_map(static fn (array $list): array => array_map(static fn (string $key): string => self::keyOf(str_replace('{permalink}', $permalink, $key)), $list), $keys);
    }

    /**
     * The known plugin registrations in the shape `routedViolations()` reads: class => [key as the table keys it => reason].
     *
     * @param array<class-string, array<string, string>> $known as `KNOWN_PLUGIN_KEYS` is written
     *
     * @return array<class-string, array<string, string>>
     */
    private static function knownTableKeys(array $known): array
    {
        $permalink = \Idno\Common\Entity::getPermalinkRoute();

        return array_map(static function (array $keys) use ($permalink): array {
            $mapped = [];
            foreach ($keys as $key => $reason) {
                $mapped[self::keyOf(str_replace('{permalink}', $permalink, $key))] = $reason;
            }

            return $mapped;
        }, $known);
    }

    /**
     * The booted table with the fixture pages routed by the table registered as the fixtures register them: the real table, and the namers of the
     * fixtures in it, so the check runs on a table that has a page that names a routed action before any page of core does.
     *
     * @return array{0: PageHandler, 1: array<class-string, list<string>>}
     */
    private static function tableWithFixtures(): array
    {
        $table = new PageHandler();
        foreach (Idno::site()->routes() as $key => $handler) {
            $table[$key] = $handler;
        }
        $table->addRoute('/_test/routed/word/:id/?', \Tests\Fixtures\RoutedPlaceholder::class);
        $table->addRoute('/_test/routed-shell/:id/.*', \Tests\Fixtures\RoutedFixtureShell::class);
        $fixtures = [
            \Tests\Fixtures\RoutedPlaceholder::class => [self::keyOf('/_test/routed/word/:id/?')],
            \Tests\Fixtures\RoutedFixtureShell::class => [self::keyOf('/_test/routed-shell/:id/.*')],
        ];

        return [$table, $fixtures];
    }

    /**
     * @return list<class-string> the classes that name a routed action
     */
    private static function namersOfRoutedActions(): array
    {
        $actions = array_column(RoutedActions::actions(), 'action');
        $namers = [];
        foreach (RoutedActions::namers() as $class => [$controller, $method]) {
            if (in_array($controller . '::' . $method, $actions, true)) {
                $namers[] = $class;
            }
        }

        return $namers;
    }

    public function testEveryRoutedHandlerIsRegisteredUnderTheSnapshotsKeys(): void
    {
        [$table, $fixtures] = self::tableWithFixtures();
        $namers = self::namersOfRoutedActions();

        $this->assertContains(\Tests\Fixtures\RoutedPlaceholder::class, $namers, 'the fixtures name routed actions, so the check runs on the real table with namers in it');
        $this->assertContains(\Tests\Fixtures\RoutedFixtureShell::class, $namers);
        $this->assertSame([], self::routedViolations($table, $namers, self::tableKeys(self::ROUTED_KEYS) + $fixtures, self::knownTableKeys(self::KNOWN_PLUGIN_KEYS)), 'the real table');
    }

    public function testThePinnedKeysOfTheKeptShellsAreTheBootedTables(): void
    {
        $table = Idno::site()->routes();
        $required = self::tableKeys(self::ROUTED_KEYS);
        $known = self::knownTableKeys(self::KNOWN_PLUGIN_KEYS);
        $optional = self::tableKeys(self::OPTIONAL_KNOWN_KEYS);
        $checked = 0;
        foreach ($required as $class => $keys) {
            // (a placeholder of core's place is held by the snapshot's test; one the bundled plugins register is pinned here)
            if (str_contains($class, '\\Placeholder\\') && !isset($known[$class])) {
                continue;
            }
            ++$checked;
            $held = [];
            foreach ($table as $key => $handler) {
                if (strtolower(ltrim((string) $handler, '\\')) === strtolower($class)) {
                    $held[] = (string) $key;
                }
            }
            // every key core registers for it is held, and every other key it is held under is a listed plugin registration; the listed ones that are held
            // are exactly the ones the enabled plugins register (those that need a plugin that is not always enabled may be absent)
            $expected = array_merge($keys, array_diff(array_keys($known[$class] ?? []), $optional[$class] ?? []));
            $this->assertEqualsCanonicalizing($expected, array_values(array_diff($held, $optional[$class] ?? [])), $class . ': the keys core and the bundled plugins register it under');
            $this->assertSame([], array_values(array_diff($held, $keys, array_keys($known[$class] ?? []))), $class . ': nothing else');
        }
        $this->assertSame(4, $checked, 'the two pages core registers under their own classes, and the content form and delete the bundled plugins register');
    }

    /**
     * A kept shell that names a routed action, as the permalink page will: core registers it under its snapshot keys and the bundled plugins under
     * patterns of their own, which `KNOWN_PLUGIN_KEYS` lists (in the shape the constant is written, passed through the helper the real-table test uses).
     */
    public function testAKeptShellWithListedPluginRegistrationsPassesAndAnUnlistedOneFails(): void
    {
        $shell = \Tests\Fixtures\RoutedFixtureShell::class;
        $required = self::tableKeys([$shell => ['/core/:id/?', '{permalink}/?']]);
        $listed = [$shell => ['/plugin-a/:id/.*' => 'a plugin\'s content type', '/plugin-b/:id/.*' => 'another']];
        $table = new PageHandler();
        foreach (['/core/:id/?', \Idno\Common\Entity::getPermalinkRoute() . '/?', '/plugin-a/:id/.*', '/plugin-b/:id/.*'] as $pattern) {
            $table->addRoute($pattern, $shell);
        }

        $this->assertSame([], self::routedViolations($table, [$shell], $required, self::knownTableKeys($listed)));

        $table->addRoute('/plugin-c/:id/.*', $shell);
        $found = self::routedViolations($table, [$shell], $required, self::knownTableKeys($listed));
        $this->assertCount(1, $found);
        $this->assertStringContainsString(self::keyOf('/plugin-c/:id/.*') . ', which is neither', $found[0]);
    }

    public function testAnyWayARoutedHandlerCanLoseItsPlaceIsFound(): void
    {
        $class = \Idno\Pages\Entity\View::class;
        $required = [$class => ['/a/?', '/b/?']];
        $known = [$class => ['/plugin/.*' => 'a plugin']];
        $namers = [$class];
        $table = static function (array $routes): PageHandler {
            $table = new PageHandler();
            foreach ($routes as $key => $handler) {
                $table->addRoute($key, $handler);
            }

            return $table;
        };
        $ok = ['/a/?' => $class, '/b/?' => $class, '/plugin/.*' => $class];

        $this->assertSame([], self::routedViolations($table($ok), $namers, $required, $known), 'core\'s keys and a known plugin registration');
        // a namer nobody listed
        $this->assertStringContainsString('has no listed core keys', implode("\n", self::routedViolations($table($ok), $namers, [], $known)));
        // registered under no key at all
        $this->assertStringContainsString('is registered under no key', implode("\n", self::routedViolations($table(['/a/?' => ClaimingPage::class, '/b/?' => ClaimingPage::class]), $namers, $required, $known)));
        // a key it lost to another page, and one nothing is registered at
        $lost = implode("\n", self::routedViolations($table(['/a/?' => $class, '/b/?' => ClaimingPage::class]), $namers, $required, $known));
        $this->assertStringContainsString('does not hold /b/?, which core registered for it: it is tests\fixtures\claimingpage', $lost);
        $this->assertStringContainsString('and nothing is registered there', implode("\n", self::routedViolations($table(['/a/?' => $class]), $namers, $required, $known)));
        // a registration of the same class that is no core key and is not a known plugin's
        $this->assertStringContainsString('/other/.*, which is neither', implode("\n", self::routedViolations($table($ok + ['/other/.*' => $class]), $namers, $required, $known)));
        // a hijack in front of a key changes nothing here: the key still holds the class; the router's order is the snapshot test's
        $this->assertSame([], self::routedViolations($table($ok), $namers, $required, $known));
    }

    public function testAPlaceholderOfItsOwnHoldsCoresPlace(): void
    {
        // a table as core's, with the two placeholders where the classes they replace were registered
        $permalink = \Idno\Common\Entity::getPermalinkRoute();
        $expected = self::expectedKeys();
        $table = new PageHandler();
        foreach ($expected as $key) {
            if ($key === self::MARKER) {
                $table->addRoute(self::PLUGIN_TIME, ControllerRoute::class);
                continue;
            }
            $handler = ControllerRoute::class;
            foreach (array_intersect_key(self::ROUTED_KEYS, array_flip([\Idno\Legacy\Placeholder\AnnotationView::class, \Idno\Legacy\Placeholder\AnnotationDelete::class])) as $class => $keys) {
                if (in_array(self::keyOf(str_replace('{permalink}', $permalink, $key)), array_map(static fn (string $k): string => self::keyOf(str_replace('{permalink}', $permalink, $k)), $keys), true)) {
                    $handler = $class;
                }
            }
            $table->addRoute($key, $handler);
        }

        $this->assertSame([], self::snapshotViolations(self::keysOf($table), $expected, self::keyOf(self::PLUGIN_TIME)), 'the placeholders hold the places and the order of the keys');
        $this->assertSame(\Idno\Legacy\Placeholder\AnnotationView::class, PageHandler::chosenFor($table, '/view/abc/annotations/def'));
        $this->assertSame(\Idno\Legacy\Placeholder\AnnotationDelete::class, PageHandler::chosenFor($table, '/2026/hello/annotation/delete'));
        // and a plugin's hijack of a placeholder's pattern is chosen in front of it, which the router's own lookup decides
        $table->hijackRoute('/view/:id/annotations/:id?', ClaimingPage::class);
        $this->assertSame(ClaimingPage::class, PageHandler::chosenFor($table, '/view/abc/annotations/def'));
    }

    public function testAKeptShellAndAPlaceholderHoldCoresPlace(): void
    {
        $table = self::fixtureTable();
        $table->addRoute('/_test/claim(.*)', ClaimingPage::class);   // a plugin's later pattern changes nothing

        $this->assertSame([], self::violations(self::fixtureRoutes(), $table, ['/_test/claimable/?', '/_test/markdown/([^/]+)/?', self::MARKER]));
    }

    public function testAPatternThatIsNotRegisteredOrHoldsAnotherClassIsFound(): void
    {
        $snapshot = ['/_test/claimable/?', '/_test/markdown/([^/]+)/?', self::MARKER];
        $found = implode("\n", self::violations(self::fixtureRoutes(), new PageHandler(), $snapshot));
        $this->assertStringContainsString('claimable: core\'s pattern /_test/claimable/? matches /_test/claimable, a path the route serves, and no placeholder or shell of the route is registered for it', $found);
        $this->assertStringContainsString('markdown: core\'s pattern /_test/markdown/([^/]+)/? matches /_test/markdown/abc', $found);

        $table = new PageHandler();
        $table->addRoute('/_test/claimable/?', ClaimingPage::class);
        $table->addRoute('/_test/markdown/([^/]+)/?', ReplacedPage::class);
        $found = implode("\n", self::violations(self::fixtureRoutes(), $table, $snapshot));
        $this->assertStringContainsString('claimable: core\'s pattern /_test/claimable/? matches', $found, 'another class in its place');
        $this->assertStringContainsString('markdown: core\'s pattern /_test/markdown/([^/]+)/? matches', $found, 'a route with no shell holds only the placeholder: another route\'s shell is not its own');
    }

    public function testASnapshotKeyThatIsDroppedIsFound(): void
    {
        $this->assertSame([], self::snapshotViolations(['/early/?', '/feed\.xml', '/m', '/late/?'], self::smallSnapshot(), '/m'));

        $found = implode("\n", self::snapshotViolations(['/early/?', '/m', '/late/?'], self::smallSnapshot(), '/m'));
        $this->assertStringContainsString('/feed\.xml is not registered', $found, 'a moved page that deletes its registration');
        $this->assertStringContainsString('/late/? is not registered', implode("\n", self::snapshotViolations(['/early/?', '/feed\.xml', '/m'], self::smallSnapshot(), '/m')), 'a late component\'s page too');
    }

    public function testAKeyOnTheWrongSideOfThePluginsRoutesIsFound(): void
    {
        // a late page registered before the plugins (the placeholder put in `Idno::registerPages()`), and an early one registered after them
        $before = implode("\n", self::snapshotViolations(['/early/?', '/feed\.xml', '/late/?', '/m'], self::smallSnapshot(), '/m'));
        $this->assertStringContainsString('/late/? is registered before the plugins\' routes, and core registered it after', $before);
        $after = implode("\n", self::snapshotViolations(['/early/?', '/m', '/feed\.xml', '/late/?'], self::smallSnapshot(), '/m'));
        $this->assertStringContainsString('/feed\.xml is registered after the plugins\' routes, and core registered it before', $after);
    }

    public function testAnOrderThatChangedOnTheSameSideIsFound(): void
    {
        $found = implode("\n", self::snapshotViolations(['/feed\.xml', '/early/?', '/m', '/late/?'], self::smallSnapshot(), '/m'));

        $this->assertStringContainsString('the order of core\'s registrations changed', $found);
        $this->assertStringContainsString('the boundary of plugin time (/m) is not registered', implode("\n", self::snapshotViolations(['/early/?', '/feed\.xml', '/late/?'], self::smallSnapshot(), '/m')));
        // a plugin's own keys, anywhere, change nothing
        $this->assertSame([], self::snapshotViolations(['/a-plugin', '/early/?', '/feed\.xml', '/plugin-too', '/m', '/late/?', '/another'], self::smallSnapshot(), '/m'));
    }

    public function testAPlaceholderUnderAPatternThatIsNotCoresIsFound(): void
    {
        // the placeholder of another pattern, registered first, is chosen for the path: core's place is not the one held
        $routes = new RouteCollection();
        $routes->add('feedish', new Route('/{lead}feed{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?']));
        $table = new PageHandler();
        $table->addRoute('/fe(.*)', ControllerRoute::class);
        $table->addRoute('/feed/?', ControllerRoute::class);

        $this->assertStringContainsString('feedish: the legacy router chooses Idno\Legacy\ControllerRoute under /fe(.*) for /feed, which is not one of the registrations core made before any page moved', implode("\n", self::violations($routes, $table, ['/feed/?', self::MARKER])));
    }

    public function testARouteWhosePathCoresPatternMatchesNeedsItsPlaceholder(): void
    {
        $routes = new RouteCollection();
        $routes->add('shadow', new Route('/{lead}feed.xml{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?']));
        $routes->add('elsewhere', new Route('/{lead}somewhere{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?']));
        $snapshot = ['/feed\.xml', '/feed/?', self::MARKER];

        $found = implode("\n", self::violations($routes, new PageHandler(), $snapshot));

        $this->assertStringContainsString('shadow: core\'s pattern /feed\.xml matches /feed.xml, a path the route serves, and no placeholder or shell of the route is registered for it', $found);
        $this->assertStringNotContainsString('elsewhere:', $found, 'a path no snapshot pattern matches');
    }

    /**
     * A plugin's page under a member's profile, as Portfolios registers them: the route, the core catch-all that also matches it, and the table with the
     * plugin's own placeholder registered where the plugin's reservation puts it.
     *
     * @return array{0: RouteCollection, 1: list<string>, 2: array<string, list<string>>}
     */
    private static function profileCase(): array
    {
        $routes = new RouteCollection();
        $routes->add('plugin_profile_list', new Route('/{lead}profile/{handle}/things{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+']));
        $catchAll = '/profile/([^\\/]+)/([A-Za-z\\-\\/]+)+';

        return [$routes, [$catchAll, self::MARKER], ['/{lead}profile/{handle}/things{slash}' => [$catchAll]]];
    }

    // Catches: a plugin that puts its own pages ahead of a core page (here the member's profile) being waved through: only the listed address may precede
    // the catch-all it is listed for.
    public function testAPluginRouteAheadOfACoreCatchAllPassesOnlyWhenItIsListed(): void
    {
        [$routes, $snapshot, $listed] = self::profileCase();
        $ahead = new PageHandler();
        $ahead->addRoute('/profile/([^/]+)/things/?', ControllerRoute::class);
        $ahead->addRoute($snapshot[0], ClaimingPage::class);

        $this->assertSame([], self::violations($routes, $ahead, $snapshot, $listed), 'listed, and chosen ahead of the catch-all');
        $this->assertStringContainsString('the legacy router chooses ' . ControllerRoute::class . ' under /profile/([^/]+)/things/? for /profile/abc/things, which is not one of the registrations core made', implode("\n", self::violations($routes, $ahead, $snapshot, [])), 'not listed');
        $this->assertStringContainsString('not one of the registrations core made', implode("\n", self::violations($routes, $ahead, $snapshot, ['/{lead}profile/{handle}/other{slash}' => [$snapshot[0]]])), 'another route\'s entry is no allowance');

        $behind = new PageHandler();
        $behind->addRoute($snapshot[0], ClaimingPage::class);
        $behind->addRoute('/profile/([^/]+)/things/?', ControllerRoute::class);
        $this->assertStringContainsString('the legacy router chooses ' . ClaimingPage::class . ' under ' . $snapshot[0], implode("\n", self::violations($routes, $behind, $snapshot, $listed)), 'listed but registered behind the catch-all');

        $this->assertStringContainsString('it is allowed to precede /elsewhere/(.*), which does not match /profile/abc/things', implode("\n", self::violations($routes, $ahead, $snapshot, ['/{lead}profile/{handle}/things{slash}' => [$snapshot[0], '/elsewhere/(.*)']])), 'an entry that shadows nothing is dropped');
    }

    // Catches: a route of a plugin that is off hiding a defect that does not depend on the plugin being on (here a route no sample path matches), or being
    // asked for the registrations only an enabled plugin makes.
    public function testARouteOfAPluginThatIsOffIsStillCheckedForWhatDoesNotNeedIt(): void
    {
        [$routes, $snapshot, $listed] = self::profileCase();
        $routes->add('plugin_profile_never', new Route('/{lead}profile/{handle}/never/{id}{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+', 'id' => '[A-Z]{3}']));
        $off = static fn (mixed $controller): bool => $controller === MovedController::class . '::page';

        $found = implode("\n", self::violations($routes, new PageHandler(), $snapshot, $listed, $off));

        $this->assertStringContainsString('plugin_profile_never: no sample path matches the route', $found);
        $this->assertStringNotContainsString('plugin_profile_list:', $found, 'its placeholder is not registered while the plugin is off, and that is not a violation');
        $this->assertStringContainsString('plugin_profile_list: core\'s pattern', implode("\n", self::violations($routes, new PageHandler(), $snapshot, $listed, static fn (): bool => false)), 'the same route of a plugin that is on needs its placeholder');
    }

    // Catches: the allowance outliving the plugin page it was made for, or the page not really being chosen ahead of the catch-all on the booted site.
    public function testEveryAllowanceIsExercisedOnTheBootedSite(): void
    {
        $routes = Idno::container()->get('router')->getRouteCollection();
        $table = Idno::site()->routes();
        $byPath = [];
        foreach ($routes as $route) {
            $byPath[$route->getPath()] = $route;
        }
        foreach (self::PLUGIN_MAY_PRECEDE as $path => $keys) {
            $this->assertArrayHasKey($path, $byPath, $path . ' is a route');
            if (self::pluginIsOff($byPath[$path]->getDefault('_controller'))) {
                continue;
            }
            $sample = (string) self::sampleOf($byPath[$path]);
            $chosen = self::chosenKey($table, $sample);
            $this->assertNotNull($chosen, $sample);
            foreach ($keys as $key) {
                $key = self::keyOf($key);
                $this->assertNotNull(PageHandler::handlerFor([$key => 'x'], $sample), $key . ' matches ' . $sample);
                $this->assertLessThan(array_search($key, self::keysOf($table), true), array_search($chosen, self::keysOf($table), true), $sample . ' is chosen ahead of ' . $key);
            }
        }
    }

    public function testTheChosenKeyIsTheOneHandlerForChooses(): void
    {
        $table = new PageHandler();
        $table->addRoute('/(.*)', ClaimingPage::class);
        $table->addRoute('/feed/?', ControllerRoute::class);
        $table->addRoute('/exact', ReplacedPage::class);

        foreach (['/feed', '/exact', '/zzz', '/'] as $path) {
            $key = self::chosenKey($table, $path);
            $this->assertSame(PageHandler::handlerFor($table, $path), $key === null ? null : $table[$key], $path);
        }
        $this->assertSame('/exact', self::chosenKey($table, '/exact'), 'an exact key before any pattern');
    }

    public function testAHijackedPatternInFrontOfThePlaceholderIsFoundByTheChoice(): void
    {
        $table = self::fixtureTable();
        $table->hijackRoute('/_test/(.*)', ClaimingPage::class);

        $this->assertStringContainsString('the legacy router chooses ' . ClaimingPage::class . ' under /_test/(.*) for /_test/claimable', implode("\n", self::violations(self::fixtureRoutes(), $table, [])));
    }

    public function testASampleIsGeneratedFromTheRequirementAndFailsWhenNoneMatches(): void
    {
        $routes = new RouteCollection();
        $hex = new Route('/{lead}_test/claimable/{id}{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?', 'id' => '[a-f0-9]{24}']);
        $never = new Route('/{lead}_test/claimable/{id}{slash}', ['_controller' => MovedController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Z]{3}']);
        $routes->add('never', $never);

        $this->assertSame('/_test/claimable/' . str_repeat('a', 24), (new \ReflectionMethod(self::class, 'sampleOf'))->invoke(null, $hex));
        $this->assertStringContainsString('never: no sample path matches the route', implode("\n", self::violations($routes, new PageHandler(), [])));
    }

    public function testAControllerWhoseShellIsAMarkdownPermalinkMustSayItIsOne(): void
    {
        $routes = new RouteCollection();
        $routes->add('unmarked', new Route('/{lead}_test/claimable{slash}', ['_controller' => UnmarkedShellController::class . '::page', 'lead' => '', 'slash' => ''], ['lead' => '/?', 'slash' => '/?']));
        $table = new PageHandler();
        $table->addRoute('/_test/claimable/?', ReplacedPage::class);

        $this->assertSame(['unmarked: its shell ' . ReplacedPage::class . ' is a Markdown permalink, and it does not say it is one (markdownPermalink)'], self::violations($routes, $table, []));
    }

    public function testTheSnapshotIsWellFormed(): void
    {
        $snapshot = self::snapshot();

        $this->assertSame(1, count(array_keys($snapshot['routes'], self::MARKER, true)), 'one marker');
        $this->assertSame(array_values(array_unique($snapshot['routes'])), $snapshot['routes'], 'no key twice');
        foreach ($snapshot['omitted'] as $key => $reason) {
            $this->assertNotContains($key, $snapshot['routes'], $key . ' is omitted on purpose and is not in the snapshot');
            $this->assertNotSame('', trim($reason), $key . ' says why');
        }
    }

    public function testEverySitePageRouteOfTheSiteHoldsCoresPlace(): void
    {
        $routes = Idno::container()->get('router')->getRouteCollection();
        $core = array_values(array_filter(self::expectedKeys(), static fn (string $key): bool => $key !== self::MARKER));
        $pages = 0;
        $held = 0;
        foreach ($routes as $route) {
            $controller = $route->getDefault('_controller');
            $page = (is_string($controller) || is_array($controller)) ? SitePage::of($controller) : null;
            $sample = $page === null ? null : self::sampleOf($route);
            if ($page !== null) {
                ++$pages;
                foreach ($sample === null ? [] : $core as $key) {
                    if (PageHandler::handlerFor([$key => 'x'], $sample) !== null) {
                        ++$held;
                        break;
                    }
                }
            }
        }
        $this->assertGreaterThan(0, $pages, 'the scan saw site page routes');
        $this->assertGreaterThan(10, $held, 'and routes whose paths core\'s patterns match (the home page\'s, the small endpoints\', the fixture\'s)');

        $this->assertSame([], self::violations($routes, Idno::site()->routes(), self::expectedKeys()));
    }

    public function testCoresRegistrationsAreTheSnapshotOfBeforeAnyPageMoved(): void
    {
        $this->assertSame([], self::snapshotViolations(self::keysOf(Idno::site()->routes()), self::expectedKeys(), self::keyOf(self::PLUGIN_TIME)), 'every core key is still registered, in order, on the same side of the plugins\' routes: a page that moves keeps its place');
    }
}
