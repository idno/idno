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

#[SitePage('Fixture\GateAdmin', settingsPage: true)]
final class SettingsPagesGateAdminController
{
    #[IsGranted('ROLE_ADMIN')]
    public function guarded(): void
    {
    }

    #[IsGranted('ROLE_USER')]
    public function onlyAMember(): void
    {
    }

    public function open(): void
    {
    }
}

#[SitePage('Fixture\GateAccount', accountPage: true)]
final class SettingsPagesGateAccountController
{
    #[IsGranted('ROLE_USER')]
    public function member(): void
    {
    }

    #[IsGranted(SitePermission::WRITE)]
    public function writer(): void
    {
    }

    #[IsGranted('ROLE_ADMIN')]
    public function onlyAnAdministrator(): void
    {
    }

    public function open(): void
    {
    }
}

/**
 * The gate of every settings page is declared on its action and held here, so that a page, or the action that saves it, cannot be added with no one
 * asked for: every site page under `/admin` and the user search ask for an administrator, and every one under `/account` but the three a visitor uses
 * asks for a member (or for a member who may write). The refusal is the page's own 403, drawn by the lifecycle after the page's events.
 */
final class SettingsPagesGateTest extends TestCase
{
    /** The pages under `/account/` that a visitor uses: the registration and the two steps of a password reset. */
    private const VISITOR_PAGES = ['idno_register', 'idno_password', 'idno_password_reset'];

    /** The page outside `/admin/` that only an administrator may use. */
    private const ADMIN_PAGES = ['idno_search_users'];

    /** The gates an account page may ask for: a member, or a member the site lets write. */
    private const MEMBER_GATES = ['ROLE_USER', SitePermission::WRITE];

    /**
     * The gates the route's action asks for (`#[IsGranted]` on the method and on the class).
     *
     * @return list<string>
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

        return array_values(array_filter(array_map(static fn (\ReflectionAttribute $a): mixed => $a->newInstance()->attribute, $attributes), 'is_string'));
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
     * @return list<string> the site pages under `/admin` (and the user search) that do not ask for an administrator
     */
    private static function ungatedAdminPages(RouteCollection $routes): array
    {
        $found = [];
        foreach ($routes as $name => $route) {
            $controller = $route->getDefault('_controller');
            if ((!is_string($controller) && !is_array($controller)) || SitePage::of($controller) === null || self::isFixture($route)) {
                continue;
            }
            if (preg_match('~^admin(?:/|$)~i', self::addressOf($route)) !== 1 && !in_array($name, self::ADMIN_PAGES, true)) {
                continue;
            }
            if (!in_array('ROLE_ADMIN', self::gatesOf($route), true)) {
                $found[] = $name . ' (' . $route->getPath() . '): an administration page that does not ask for an administrator';
            }
        }

        return $found;
    }

    /**
     * @return list<string> the site pages under `/account` (but the visitor's) that ask for no member
     */
    private static function ungatedAccountPages(RouteCollection $routes): array
    {
        $found = [];
        foreach ($routes as $name => $route) {
            $controller = $route->getDefault('_controller');
            if ((!is_string($controller) && !is_array($controller)) || SitePage::of($controller) === null || self::isFixture($route)) {
                continue;
            }
            if (preg_match('~^account(?:/|$)~i', self::addressOf($route)) !== 1 || in_array($name, self::VISITOR_PAGES, true)) {
                continue;
            }
            if (array_intersect(self::gatesOf($route), self::MEMBER_GATES) === []) {
                $found[] = $name . ' (' . $route->getPath() . '): an account page that asks for no member';
            }
        }

        return $found;
    }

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
