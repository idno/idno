<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Core\PageHandler;
use Idno\Http\Page\SitePage;
use Idno\Legacy\ControllerRoute;
use Idno\Legacy\LegacyRouteOverride;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A plugin whose controller serves an address the legacy route table also has reserves it from its `Main::registerPages()`
 * (`PageHandler::reserveForController()`), so that the legacy router's choice for the address is the controller's. Asked of a copy of the
 * booted site's own table, with the question `LegacyRouteOverride` asks of every site page's request.
 */
final class ReserveForControllerTest extends TestCase
{
    private static function table(): PageHandler
    {
        return clone Idno::site()->routes();
    }

    /**
     * @return list<string> the table's patterns, in the order the legacy router tries them
     */
    private static function patterns(PageHandler $table): array
    {
        return array_keys(iterator_to_array($table));
    }

    /** Catches: the legacy profile page answering an address a plugin's controller claims (an ActivityPub actor answered as a profile, federation broken). */
    public function testAReservedCoreAddressGoesToThePluginController(): void
    {
        $table = self::table();
        $page = new SitePage(name: 'Fixture\ReservedProfile');
        $before = self::patterns($table);
        // (a request keeps the router's choice once asked: each question is a request of its own)
        $this->assertTrue(LegacyRouteOverride::handsBack($page, $table, Request::create('/profile/someone/')), 'core\'s profile page has the address');

        $table->reserveForController('/profile/([^\/]+)/?');

        $this->assertFalse(LegacyRouteOverride::handsBack($page, $table, Request::create('/profile/someone/')), 'the plugin\'s controller has it');
        $this->assertSame($before, self::patterns($table), 'the pattern kept its place: the addresses after it are routed as before');
        $this->assertSame(ControllerRoute::class, PageHandler::handlerFor($table, '/profile/someone/'));
    }

    /** Catches: a new address of a plugin's controller still answered by a broader legacy pattern registered before it (the profile's sub-pages). */
    public function testAReservedNewAddressIsAheadOfPatternsThatWouldMatchIt(): void
    {
        $table = self::table();
        $page = new SitePage(name: 'Fixture\ReservedNew');
        $this->assertTrue(LegacyRouteOverride::handsBack($page, $table, Request::create('/profile/someone/fixture-reserved/')), 'core\'s pattern for a profile\'s sub-pages matches the address');

        $table->reserveForController('/profile/([^\/]+)/fixture-reserved/?');

        $this->assertFalse(LegacyRouteOverride::handsBack($page, $table, Request::create('/profile/someone/fixture-reserved/')), 'the plugin\'s controller has it');
        $this->assertSame('/profile/([^\/]+)/fixture-reserved/?', self::patterns($table)[0]);
    }
}
