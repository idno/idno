<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Http\Page\SitePage;
use Idno\Kernel;
use Idno\Security\SitePermission;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** A plain controller (no `#[SitePage]`) the synthetic routes point at. */
#[IsGranted('ROLE_ADMIN')]
final class SettingsPagesGatePlainGuardedController
{
    /** The action the synthetic routes point at. */
    public function page(): void
    {
    }
}

/** A plain controller (no `#[SitePage]`) with no gate. */
final class SettingsPagesGatePlainOpenController
{
    /** The action the synthetic routes point at. */
    public function page(): void
    {
    }
}

/** A site page controller marked as an admin page, with an action for each gate an admin page may ask for or lack. */
#[SitePage('Fixture\GateAdmin', settingsPage: true)]
final class SettingsPagesGateAdminController
{
    /** An admin action that asks for an administrator. */
    #[IsGranted('ROLE_ADMIN')]
    public function guarded(): void
    {
    }

    /** An admin action that asks for a member only, not an administrator. */
    #[IsGranted('ROLE_USER')]
    public function onlyAMember(): void
    {
    }

    /** An admin action that asks for nothing. */
    public function open(): void
    {
    }

    /** An admin action whose gate holds for POST only. */
    #[IsGranted('ROLE_ADMIN', methods: ['POST'])]
    public function onlyForPost(): void
    {
    }

    /** An admin action whose gate sets a status code. */
    #[IsGranted('ROLE_ADMIN', statusCode: 403)]
    public function withAStatusCode(): void
    {
    }

    /** An admin action whose gate names a subject. */
    #[IsGranted('ROLE_ADMIN', subject: 'post')]
    public function withASubject(): void
    {
    }

    /** An admin action whose gate carries a message and an exception code. */
    #[IsGranted('ROLE_ADMIN', message: 'No.', exceptionCode: 7)]
    public function withAMessage(): void
    {
    }
}

/** A site page controller marked as an account page, with an action for each gate an account page may ask for or lack. */
#[SitePage('Fixture\GateAccount', accountPage: true)]
final class SettingsPagesGateAccountController
{
    /** An account action that asks for a member. */
    #[IsGranted('ROLE_USER')]
    public function member(): void
    {
    }

    /** An account action that asks for a member who may write. */
    #[IsGranted(SitePermission::WRITE)]
    public function writer(): void
    {
    }

    /** An account action that asks for an administrator. */
    #[IsGranted('ROLE_ADMIN')]
    public function onlyAnAdministrator(): void
    {
    }

    /** An account action that asks for nothing. */
    public function open(): void
    {
    }
}

/**
 * The gate of every page under `/admin` and `/account` is declared on its controller (the class, or the action when it asks for more) and held here, so
 * that a page, or the action that saves it, cannot be added with no one asked for: EVERY route of the container's collection under `/admin` (and the
 * user search) asks for an administrator, and every one under `/account` but the three a visitor uses asks for a member (or for a member who may
 * write), whether it is a site page or a plain controller. The refusal of a site page is the page's own 403, drawn by the lifecycle after the page's
 * events. An action routed by the legacy table (`#[RoutedByLegacyTable]`) has no route of its own: those of the pages that edit and delete content are
 * listed here by name with the gate each asks for (`CONTENT_PAGES`).
 */
final class SettingsPagesGateTest extends TestCase
{
    /**
     * The pages under `/account/` that a visitor uses, with why.
     */
    private const VISITOR_PAGES = [
        'idno_register' => 'a visitor registers (with an invitation, or on an open site)',
        'idno_password' => 'a visitor who forgot their password asks for a link',
        'idno_password_reset' => 'a visitor sets a new password with the code in the link',
    ];

    /** The page outside `/admin/` that only an administrator may use. */
    private const ADMIN_PAGES = ['idno_search_users'];

    /**
     * The pages that edit, delete and upload content (most are routed by the legacy table and have no route of their own), with the gate each asks
     * for: what its legacy page asked (`createGatekeeper()`: a member the site lets write).
     */
    private const CONTENT_PAGES = [
        \Idno\Http\Controller\ContentController::class . '::edit' => [SitePermission::WRITE],
        \Idno\Http\Controller\ContentController::class . '::delete' => [SitePermission::WRITE],
        \Idno\Http\Controller\ContentController::class . '::geocode' => [SitePermission::WRITE],
        // the pages that act on any post by its id: a visitor is refused the delete by the gate (the legacy page asked `gatekeeper()`) and a member the site
        // lets read and not write is refused it with the page's own 403, a removal of a file asks that the member may write, and the form asks nothing of its own
        // (the legacy page sent a visitor on, and drew the 403 itself when the member could not edit)
        \Idno\Http\Controller\ContentController::class . '::editAny' => [],
        \Idno\Http\Controller\ContentController::class . '::deleteAny' => ['ROLE_USER'],
        \Idno\Http\Controller\ContentController::class . '::deleteAttachment' => [SitePermission::WRITE],
        \Idno\Http\Controller\ContentController::class . '::share' => ['ROLE_USER'],
    ];

    /** The gates an account page may ask for: a member, or a member the site lets write. */
    private const MEMBER_GATES = ['ROLE_USER', SitePermission::WRITE];

    /**
     * The gates the route's action asks for (`#[IsGranted]` on the method and on the class).
     *
     * @return list<string> The roles and permissions the action asks for, left out when the `#[IsGranted]` that names them also carries an option.
     */
    private static function gatesOf(Route $route): array
    {
        $controller = $route->getDefault('_controller');
        [$class, $method] = is_array($controller)
            ? [is_object($controller[0]) ? $controller[0]::class : $controller[0], $controller[1]]
            : (str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke']);
        $reflection = new \ReflectionClass($class);
        $attributes = $reflection->getAttributes(IsGranted::class, \ReflectionAttribute::IS_INSTANCEOF);
        if ($reflection->hasMethod($method)) {
            $attributes = [...$attributes, ...$reflection->getMethod($method)->getAttributes(IsGranted::class, \ReflectionAttribute::IS_INSTANCEOF)];
        }

        // An `#[IsGranted]` that carries an option is no sufficient gate: `methods` leaves the other methods open, `statusCode` replaces the page's own 403 with
        // Symfony's, and a subject, message or exception code are not what the pattern asks for
        $plain = array_filter(array_map(static fn (\ReflectionAttribute $a): IsGranted => $a->newInstance(), $attributes), static fn (IsGranted $g): bool => $g->subject === null && $g->message === null && $g->statusCode === null && $g->exceptionCode === null && $g->methods === []);

        return array_values(array_filter(array_map(static fn (IsGranted $g): mixed => $g->attribute, $plain), 'is_string'));
    }

    /** Whether the route is a test fixture's (`Tests\Fixtures\`: they prove the page lifecycle on addresses under `/account` and are no page of the site). */
    private static function isFixture(Route $route): bool
    {
        $controller = $route->getDefault('_controller');
        $class = is_array($controller) ? (is_object($controller[0]) ? $controller[0]::class : (string) $controller[0]) : (string) $controller;

        return str_starts_with($class, 'Tests\\Fixtures\\');
    }

    /** The path as a person writes it: the optional leading slash, a subdirectory and the trailing slash are placeholders in the route. */
    private static function addressOf(Route $route): string
    {
        $path = (string) preg_replace('~\{(?:lead|slash)\}~', '', $route->getPath());

        return ltrim((string) preg_replace('~^(?:/?\{[A-Za-z_]+\})+~', '', $path), '/');
    }

    /**
     * Finds the administration routes that do not ask for an administrator.
     *
     * @return list<string> the routes under `/admin` (and the user search), site pages or not, that do not ask for an administrator
     */
    private static function ungatedAdminPages(RouteCollection $routes): array
    {
        $found = [];
        foreach ($routes as $name => $route) {
            if (self::isFixture($route)) {
                continue;
            }
            if (preg_match('~^admin(?:/|$)~i', self::addressOf($route)) !== 1 && !in_array($name, self::ADMIN_PAGES, true)) {
                continue;
            }
            if (!in_array('ROLE_ADMIN', self::gatesOf($route), true)) {
                $found[] = $name . ' (' . $route->getPath() . '): an administration route that does not ask for an administrator (an #[IsGranted] that carries options does not count)';
            }
        }

        return $found;
    }

    /**
     * Finds the account routes that ask for no member.
     *
     * @return list<string> the routes under `/account` (but the visitor's), site pages or not, that ask for no member
     */
    private static function ungatedAccountPages(RouteCollection $routes): array
    {
        $found = [];
        foreach ($routes as $name => $route) {
            if (self::isFixture($route) || preg_match('~^account(?:/|$)~i', self::addressOf($route)) !== 1 || array_key_exists($name, self::VISITOR_PAGES)) {
                continue;
            }
            if (array_intersect(self::gatesOf($route), self::MEMBER_GATES) === []) {
                $found[] = $name . ' (' . $route->getPath() . '): an account route that asks for no member';
            }
        }

        return $found;
    }

    /** A route to the given path whose controller is the given `Class::method`. */
    private static function route(string $path, string $method): Route
    {
        return new Route($path, ['_controller' => $method]);
    }

    // Catches: a gate test that lets an ungated action through (the check itself must fail for one)
    public function testAnUngatedAdminActionIsFound(): void
    {
        $routes = new RouteCollection();
        $routes->add('ok_admin', self::route('/{lead}admin/x{slash}', SettingsPagesGateAdminController::class . '::guarded'));
        $routes->add('open_admin', self::route('/{lead}admin/y{slash}', SettingsPagesGateAdminController::class . '::open'));
        $routes->add('member_admin', self::route('/{lead}admin/z{slash}', SettingsPagesGateAdminController::class . '::onlyAMember'));
        $routes->add('idno_search_users', self::route('/{lead}search/users{slash}', SettingsPagesGateAdminController::class . '::open'));
        $routes->add('elsewhere', self::route('/{lead}about{slash}', SettingsPagesGateAdminController::class . '::open'));

        $found = self::ungatedAdminPages($routes);

        $this->assertCount(3, $found, implode("\n", $found));
        $this->assertStringStartsWith('open_admin ', $found[0]);
        $this->assertStringStartsWith('member_admin ', $found[1]);
        $this->assertStringStartsWith('idno_search_users ', $found[2]);
    }

    // Catches: an admin action gated with an option (`methods:` leaves GET open, `statusCode:` replaces the page's own 403): it is not a sufficient gate
    public function testAGateThatCarriesOptionsIsNotASufficientGate(): void
    {
        $routes = new RouteCollection();
        $routes->add('plain_gate', self::route('/{lead}admin/a{slash}', SettingsPagesGateAdminController::class . '::guarded'));
        $routes->add('post_only_gate', self::route('/{lead}admin/b{slash}', SettingsPagesGateAdminController::class . '::onlyForPost'));
        $routes->add('status_code_gate', self::route('/{lead}admin/c{slash}', SettingsPagesGateAdminController::class . '::withAStatusCode'));
        $routes->add('message_gate', self::route('/{lead}admin/d{slash}', SettingsPagesGateAdminController::class . '::withAMessage'));
        $routes->add('subject_gate', self::route('/{lead}admin/e{slash}', SettingsPagesGateAdminController::class . '::withASubject'));

        $found = self::ungatedAdminPages($routes);

        $this->assertCount(4, $found, implode("\n", $found));
        foreach (['post_only_gate', 'status_code_gate', 'message_gate', 'subject_gate'] as $i => $name) {
            $this->assertStringStartsWith($name . ' ', $found[$i]);
        }
    }

    // Catches: a plain controller written "the new way" under /admin with no gate: it is served to anyone, and only a site page was looked at
    public function testAnUngatedPlainControllerUnderAdminIsFound(): void
    {
        $routes = new RouteCollection();
        $routes->add('plain_guarded', self::route('/{lead}admin/feed{slash}', SettingsPagesGatePlainGuardedController::class . '::page'));
        $routes->add('plain_open', self::route('/{lead}admin/feed{slash}', SettingsPagesGatePlainOpenController::class . '::page'));
        $routes->add('plain_open_in_a_subdirectory', self::route('/{subdirectory}/{lead}admin/x{slash}', SettingsPagesGatePlainOpenController::class . '::page'));

        $found = self::ungatedAdminPages($routes);

        $this->assertCount(2, $found, implode("\n", $found));
        $this->assertStringStartsWith('plain_open ', $found[0]);
        $this->assertStringStartsWith('plain_open_in_a_subdirectory ', $found[1]);
    }

    // Catches: a site page under /account that is open to a visitor, and a plain controller there that is
    public function testAnUngatedSitePageAndAnUngatedPlainControllerUnderAccountAreFound(): void
    {
        $routes = new RouteCollection();
        $routes->add('open_site_page', self::route('/{lead}account/e{slash}', SettingsPagesGateAccountController::class . '::open'));
        $routes->add('open_plain', self::route('/{lead}account/f{slash}', SettingsPagesGatePlainOpenController::class . '::page'));
        $routes->add('guarded_plain', self::route('/{lead}account/g{slash}', SettingsPagesGatePlainGuardedController::class . '::page'));

        $found = self::ungatedAccountPages($routes);

        $this->assertCount(3, $found, 'a plain controller guarded for an administrator is no member\'s gate: ' . implode("\n", $found));
        $this->assertStringStartsWith('open_site_page ', $found[0]);
    }

    // Catches: an account page a visitor reaches, or one whose gate is an administrator's
    public function testAnUngatedAccountActionIsFound(): void
    {
        $routes = new RouteCollection();
        $routes->add('ok_member', self::route('/{lead}account/a{slash}', SettingsPagesGateAccountController::class . '::member'));
        $routes->add('ok_writer', self::route('/{lead}account/b{slash}', SettingsPagesGateAccountController::class . '::writer'));
        $routes->add('open_account', self::route('/{lead}account/c{slash}', SettingsPagesGateAccountController::class . '::open'));
        $routes->add('admin_account', self::route('/{lead}account/d{slash}', SettingsPagesGateAccountController::class . '::onlyAnAdministrator'));
        $routes->add('idno_register', self::route('/{lead}account/register{slash}', SettingsPagesGateAccountController::class . '::open'));

        $found = self::ungatedAccountPages($routes);

        $this->assertCount(2, $found, implode("\n", $found));
        $this->assertStringStartsWith('open_account ', $found[0]);
        $this->assertStringStartsWith('admin_account ', $found[1]);
    }

    // Catches: an admin page, or the action that saves one, that any member can reach
    public function testEveryAdminPageAsksForAnAdministrator(): void
    {
        $kernel = new Kernel('test', true, bootLegacy: false);
        $kernel->boot();
        try {
            $routes = $kernel->getContainer()->get('router')->getRouteCollection();
            $seen = 0;
            foreach ($routes as $route) {
                if (preg_match('~^admin(?:/|$)~i', self::addressOf($route)) === 1) {
                    $seen++;
                }
            }

            $this->assertGreaterThan(0, $seen, 'the scan saw the routes of the administration pages');
            $this->assertSame([], self::ungatedAdminPages($routes));
        } finally {
            $kernel->shutdown();
        }
    }

    // Catches: a save or delete of content that any visitor, or a member the site does not let write, reaches; and an action of the content pages added unlisted
    public function testEveryContentPageAsksForWhatItsLegacyPageAsked(): void
    {
        $actions = [];
        $reflection = new \ReflectionClass(\Idno\Http\Controller\ContentController::class);
        foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getAttributes(SitePage::class) !== []) {
                $actions[] = $reflection->getName() . '::' . $method->getName();
            }
        }
        $this->assertEqualsCanonicalizing(array_keys(self::CONTENT_PAGES), $actions, 'every action of the content pages is listed with its gate');
        foreach (self::CONTENT_PAGES as $action => $gates) {
            $this->assertSame($gates, self::gatesOf(new Route('/', ['_controller' => $action])), $action);
        }
    }

    // Catches: an account page a visitor reaches
    public function testEveryAccountPageAsksForAMember(): void
    {
        $kernel = new Kernel('test', true, bootLegacy: false);
        $kernel->boot();
        try {
            $routes = $kernel->getContainer()->get('router')->getRouteCollection();

            $this->assertSame([], self::ungatedAccountPages($routes));
        } finally {
            $kernel->shutdown();
        }
    }
}
