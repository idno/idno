<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the StaticPages plugin answers to the home page's replacement event (`homepage/replace`) on a site of the test's own: nothing when no
 * static page is the home page, the page (as the page's own address would serve it) when one is, and a redirect to the root, clearing the
 * setting, when the page chosen is gone, is no static page or cannot be read.
 */
final class StaticPagesHomepageReplacementTest extends PrivateSiteTestCase
{
    protected const SHARED_SITE = true;

    /** @var array<string, string> the id of the page of each kind, by name (seeded once for the class's site) */
    private static array $ids = [];

    /** Makes an administrator, two members and one static page of each kind (public, forwarding, private, members only, draft) plus a note, once for the class. */
    protected function seedSharedSite(): void
    {
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
        $this->addUser('bob', 'correct-horse-battery-9');
        $this->addUser('carol', 'correct-horse-battery-9');
        self::$ids = $this->runInSite(
            '$admin = \Idno\Entities\User::getByHandle("ada"); $carol = \Idno\Entities\User::getByHandle("carol");'
            . '$mk = function ($title, $access, $extra = [], $owner = null) use ($admin, $carol) { $p = new \IdnoPlugins\StaticPages\StaticPage(); $p->setOwner($owner ?? $admin); $p->setTitle($title); $p->body = "<p>Body of $title</p>"; $p->setAccess($access); foreach ($extra as $k => $v) { $p->$k = $v; } $p->save(true); return $p->getID(); };'
            . '$note = new \IdnoPlugins\Status\Status(); $note->body = "a note"; $note->setOwner($admin); $note->setAccess("PUBLIC"); $note->save(true);'
            . 'return ["public" => $mk("Public page", "PUBLIC", ["slug" => "public-page"]), "forward" => $mk("Forwarding page", "PUBLIC", ["forward_url" => "http://example.test/away"]), "private" => $mk("Private page", $carol->getUUID(), [], $carol), "site" => $mk("Members page", "SITE"), "draft" => $mk("Draft page", "PUBLIC", ["publish_status" => "draft"], $carol), "note" => $note->getID()];'
        );
        // the choice of home page is the one setting the tests change: it is saved once as it is when no page is chosen, and put back after each test
        $this->runInSite('\Idno\Core\Idno::site()->config()->staticPages = []; \Idno\Core\Idno::site()->config()->save(); return 1;');
    }

    /** Puts the home page setting back to "none chosen" after each test. */
    protected function tearDown(): void
    {
        if ($this->connection !== null) {
            $this->runInSite('\Idno\Core\Idno::site()->config()->staticPages = []; \Idno\Core\Idno::site()->config()->save(); return 1;');
        }
        parent::tearDown();
    }

    /**
     * Asks the plugin for the home page as `$who` (a handle, or null for a visitor) with `$homepage` chosen, and says what it answered and what it left.
     *
     * @return array{response: ?array{status: int, location: ?string, body: string}, homepage: mixed, owner: ?string, permalink: bool, lastModified: ?string} The response (null when the plugin leaves the home page alone), what the
     *         home page setting holds afterwards, and the owner, permalink and last-modified header the page was left with.
     */
    private function ask(string $homepage, ?string $who): array
    {
        return $this->runInSite(
            '\Idno\Core\Idno::site()->config()->staticPages = ' . ($homepage === '' ? '[]' : '["homepage" => ' . $this->literal($homepage) . ']') . ';'
            . '\Idno\Core\Idno::site()->config()->save();'
            . ($who !== null ? '\Idno\Core\Idno::site()->session()->logUserOn(\Idno\Entities\User::getByHandle(' . $this->literal($who) . '));' : '')
            . '$_SERVER["REQUEST_URI"] = "/"; $_SERVER["REQUEST_METHOD"] = "GET";'
            . '$context = new \Idno\Http\Page\PageContext(\Symfony\Component\HttpFoundation\Request::create("/"), new \Idno\Http\Page\SitePage("Idno\Pages\Homepage"));'
            . '\Idno\Core\Idno::site()->setCurrentPage(new \Idno\Legacy\ControllerPage($context, false));'
            . '$renderer = \Idno\Core\Idno::container()->get(\Idno\Http\Page\PageRenderer::class);'
            . '$response = (new \IdnoPlugins\StaticPages\HomepageReplacement(\Idno\Core\Idno::site()->plugins()->get("StaticPages")))->respond($context, $renderer);'
            . 'return ["response" => $response === null ? null : ["status" => $response->getStatusCode(), "location" => $response->headers->get("Location"), "body" => (string) $response->getContent()],'
            . ' "homepage" => \Idno\Core\Idno::site()->plugins()->get("StaticPages")->getCurrentHomepageId(), "owner" => $context->owner()?->handle, "permalink" => $context->isPermalink(), "lastModified" => $context->headers()["Last-Modified"][0] ?? null];'
        );
    }

    public function testNothingIsAnsweredWhenNoStaticPageIsTheHomePage(): void
    {
        $answer = $this->ask('', null);

        $this->assertNull($answer['response']);
        $this->assertFalse($answer['permalink']);
    }

    public function testTheChosenPageIsAnsweredInItsShellAsAPermalinkOfItsOwner(): void
    {
        foreach ([self::$ids['public'], 'public-page'] as $chosen) {
            $answer = $this->ask($chosen, null);

            $this->assertSame(200, $answer['response']['status'], $chosen);
            $this->assertStringContainsString('<title class="p-name">Public page</title>', $answer['response']['body'], $chosen);
            $this->assertStringContainsString('Body of Public page', $answer['response']['body'], $chosen);
            $this->assertSame('ada', $answer['owner'], 'the page is its owner\'s');
            $this->assertTrue($answer['permalink'], 'and a permalink');
            $this->assertMatchesRegularExpression('/^\w{3}, \d\d \w{3} \d{4} \d\d:\d\d:\d\d GMT$/', (string) $answer['lastModified'], 'and was last modified when it was saved');
            $this->assertSame($chosen, $answer['homepage'], 'the setting is kept');
        }
    }

    public function testAVisitorIsForwardedToTheAddressAPageForwardsTo(): void
    {
        $answer = $this->ask(self::$ids['forward'], null);

        $this->assertSame(302, $answer['response']['status']);
        $this->assertSame('http://example.test/away', $answer['response']['location']);
        $this->assertNull($answer['lastModified'], 'nothing was drawn');
    }

    public function testAnAdministratorSeesAPageThatForwardsAVisitor(): void
    {
        $answer = $this->ask(self::$ids['forward'], 'ada');

        $this->assertSame(200, $answer['response']['status']);
        $this->assertStringContainsString('Body of Forwarding page', $answer['response']['body']);
        $this->assertNull($answer['response']['location']);
    }

    public function testAMemberIsForwardedToo(): void
    {
        $answer = $this->ask(self::$ids['forward'], 'bob');

        $this->assertSame('http://example.test/away', $answer['response']['location']);
    }

    /**
     * Home page settings that cannot be served as a page.
     *
     * @return array<string, array{0: string}> Each case's name, then the key (in the seeded ids, or itself) of what is set as the home page.
     */
    public static function unusable(): array
    {
        return ['no such page' => ['no-such-page'], 'a page that is no static page' => ['note']];
    }

    /**
     * A home page that is gone, or is no static page, is unset by an administrator (the setting is theirs) and nothing replaces the home
     * page: the ordinary one is served, with no redirect to the root (which would ask for the same page again).
     *
     * @dataProvider unusable
     */
    public function testAHomePageThatCannotBeUsedIsUnsetByAnAdministratorAndTheStreamIsServed(string $case): void
    {
        $chosen = self::$ids[$case] ?? $case;

        $answer = $this->ask($chosen, 'ada');

        $this->assertNull($answer['response']);
        $this->assertFalse($answer['homepage'], 'the setting is cleared');
    }

    /**
     * An unusable home page leaves the setting alone for a visitor and a member, and the stream is served.
     *
     * @dataProvider unusable
     */
    public function testAVisitorOrAMemberFindingAnUnusablePageLeavesTheSettingAndTheStreamIsServed(string $case): void
    {
        $chosen = self::$ids[$case] ?? $case;

        foreach ([null, 'bob'] as $who) {
            $answer = $this->ask($chosen, $who);

            $this->assertNull($answer['response'], (string) $who);
            $this->assertSame($chosen, $answer['homepage'], 'a setting only an administrator can change stays');
        }
    }

    /**
     * What the viewer may not read is not the home page: not for a visitor, not for a member, and the setting stays for them. The page's
     * own checks: the entity's `canRead()`, which includes who may see it unpublished.
     *
     * @return array<string, array{0: string, 1: list<?string>, 2: list<string>}> the page, who may not read it, who may
     */
    public static function restricted(): array
    {
        return [
            'owner only' => ['private', [null, 'bob'], ['ada', 'carol']],
            'members only' => ['site', [null], ['bob', 'ada', 'carol']],
            'a draft' => ['draft', [null, 'bob'], ['ada', 'carol']],
        ];
    }

    /**
     * A page a viewer may not read is no home page for them, and one they may read is.
     *
     * @dataProvider restricted
     *
     * @param list<?string> $cannot The viewers (null for a visitor) who may not read the page.
     * @param list<string>  $can    The handles of the members who may read the page.
     */
    public function testWhatTheViewerCannotReadIsNoHomePage(string $case, array $cannot, array $can): void
    {
        foreach ($cannot as $who) {
            $answer = $this->ask(self::$ids[$case], $who);

            $this->assertNull($answer['response'], $case . ' for ' . ($who ?? 'a visitor'));
            $this->assertSame(self::$ids[$case], $answer['homepage'], 'nothing is unset for a viewer who is only refused');
        }
        foreach ($can as $who) {
            $answer = $this->ask(self::$ids[$case], $who);

            $this->assertSame(200, $answer['response']['status'] ?? null, $case . ' for ' . $who);
        }
    }

    public function testThePluginListensToTheEvent(): void
    {
        $answer = $this->runInSite(
            '\Idno\Core\Idno::site()->config()->staticPages = ["homepage" => ' . $this->literal(self::$ids['public']) . '];'
            . '$_SERVER["REQUEST_URI"] = "/"; $_SERVER["REQUEST_METHOD"] = "GET";'
            . '$context = new \Idno\Http\Page\PageContext(\Symfony\Component\HttpFoundation\Request::create("/"), new \Idno\Http\Page\SitePage("Idno\Pages\Homepage"));'
            . '\Idno\Core\Idno::site()->setCurrentPage(new \Idno\Legacy\ControllerPage($context, false));'
            . '$renderer = \Idno\Core\Idno::container()->get(\Idno\Http\Page\PageRenderer::class);'
            . '$response = \Idno\Core\Idno::site()->events()->triggerEvent("homepage/replace", ["page" => $context, "renderer" => $renderer]);'
            . 'return [$response instanceof \Symfony\Component\HttpFoundation\Response, $response instanceof \Symfony\Component\HttpFoundation\Response && str_contains((string) $response->getContent(), "Body of Public page")];'
        );

        $this->assertSame([true, true], $answer);
    }
}
