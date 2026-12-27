<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A conditional request (`If-Modified-Since`) to a page that asks for it, over HTTP on a site of the test's own: a page a controller serves
 * (`Tests\Fixtures\SitePageFixtureController`) and a 1.x plugin's page that the Legacy pages plugin serves (`Tests\Fixtures\LegacyDrawPage`).
 */
final class ConditionalSitePageTest extends PrivateSiteTestCase
{
    protected const SHARED_SITE = true;

    /** The time the fixture pages say they last changed. */
    private const LAST_CHANGE = 1700000000;

    private const LEGACY = '/_test/site-page/draw-legacy?case=conditional';

    private const CONTROLLER = '/_test/site-page/draw-new?case=conditional';

    /** The file a streamed page writes when its stream is sent: one for the class, so that the site's environment is the same for every test. */
    private static string $marker = '';

    /** Picks the marker file for the class and removes one left behind by an earlier test. */
    protected function setUp(): void
    {
        self::$marker = self::$marker !== '' ? self::$marker : sys_get_temp_dir() . '/idno-conditional-' . bin2hex(random_bytes(6));
        parent::setUp();
        if (is_file(self::$marker)) {
            unlink(self::$marker);
        }
    }

    /** Tells the site where a streamed page writes its marker. */
    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_STREAM_MARKER' => self::$marker];
    }

    /** Switches on the Legacy pages plugin, which serves the 1.x plugin's page. */
    protected function seedSharedSite(): void
    {
        // (the 1.x plugin's page is served by the Legacy pages plugin)
        $this->assertTrue((bool) $this->runInSite('return \Idno\Core\Idno::site()->plugins()->enable("LegacyPages");'));
    }

    /** Removes the marker file once the class is done. */
    public static function tearDownAfterClass(): void
    {
        if (self::$marker !== '' && is_file(self::$marker)) {
            unlink(self::$marker);
        }
        self::$marker = '';
        parent::tearDownAfterClass();
    }

    /** Formats a Unix time as an HTTP date. */
    private static function date(int $timestamp): string
    {
        return gmdate('D, d M Y H:i:s T', $timestamp);
    }

    /** A 1.x plugin's page keeps the comparison it had on 1.x: a 304 when the client's copy is NOT newer than the change, the page when it is. */
    public function testALegacyPageAnswersAsOn1x(): void
    {
        $current = $this->answer(self::LEGACY, self::LAST_CHANGE - 86400);
        $this->assertSame(304, $current->status);
        $this->assertSame('', $current->body);

        $sent = $this->answer(self::LEGACY, self::LAST_CHANGE + 86400);
        $this->assertSame(200, $sent->status);
        $this->assertSame(self::date(self::LAST_CHANGE), $sent->header('Last-Modified'));
    }

    /** Requests a path with an If-Modified-Since header set to the given time. */
    private function answer(string $path, int $since, string $method = 'GET'): SiteResponse
    {
        return $this->site()->request($method, $path, ['If-Modified-Since' => self::date($since)]);
    }

    /** A client whose copy is current is told so with no body, and the 304 carries the page's caching and discovery lines, which update its copy. */
    public function testACurrentCopyIsAnswered304WithThePagesHeaders(): void
    {
        $current = $this->answer(self::CONTROLLER, self::LAST_CHANGE + 86400);
        $page = $this->answer(self::CONTROLLER, self::LAST_CHANGE - 86400);

        $this->assertSame(304, $current->status);
        $this->assertSame('', $current->body);
        $this->assertSame(200, $page->status);
        foreach (['cache-control', 'pragma', 'vary', 'link'] as $name) {
            $this->assertNotSame([], $page->lines($name), $name);
            $this->assertSame($page->lines($name), $current->lines($name), $name);
        }
    }

    public function testAnOlderCopyGetsThePage(): void
    {
        $response = $this->answer(self::CONTROLLER, self::LAST_CHANGE - 86400);

        $this->assertSame(200, $response->status);
        $this->assertSame(self::date(self::LAST_CHANGE), $response->header('Last-Modified'));
        $this->assertStringContainsString('A drawn page', $response->body);
    }

    public function testACopyAsNewAsTheChangeIsCurrent(): void
    {
        $this->assertSame(304, $this->answer(self::CONTROLLER, self::LAST_CHANGE)->status);
        $this->assertSame(200, $this->answer(self::CONTROLLER, self::LAST_CHANGE - 1)->status);
    }

    public function testAHeadRequestIsAnsweredToo(): void
    {
        $this->assertSame(304, $this->answer(self::CONTROLLER, self::LAST_CHANGE + 86400, 'HEAD')->status);
    }

    public function testAnIfNoneMatchBesideItMeansThePageIsSent(): void
    {
        $response = $this->site()->request('GET', self::CONTROLLER, ['If-Modified-Since' => self::date(self::LAST_CHANGE + 86400), 'If-None-Match' => '"abc"']);

        $this->assertSame(200, $response->status);
    }

    public function testADateThatIsNotADateMeansThePageIsSent(): void
    {
        foreach (['tomorrow', '1700000000'] as $value) {
            $this->assertSame(200, $this->site()->request('GET', self::CONTROLLER, ['If-Modified-Since' => $value])->status, $value);
        }
    }

    public function testTheStreamIsNotSentFor304(): void
    {
        $current = $this->answer('/_test/site-page/draw-new?case=conditional-stream', self::LAST_CHANGE + 86400);

        $this->assertSame(304, $current->status);
        $this->assertSame('', $current->body);
        $this->assertFileDoesNotExist(self::$marker);

        // (and an older copy is sent it, so that the marker proves the stream is what writes it)
        $older = $this->answer('/_test/site-page/draw-new?case=conditional-stream', self::LAST_CHANGE - 86400);
        $this->assertSame(200, $older->status);
        $this->assertSame('streamed', $older->body);
        $this->assertFileExists(self::$marker);
    }

    /** Legacy code and templates ask the current page's gatekeeper: a 1.x plugin's page keeps its comparison, a controller's page the right one. */
    public function testAskingThroughTheCurrentPageIsAnsweredByEachKindOfPage(): void
    {
        $legacy = $this->answer('/_test/site-page/draw-legacy?case=conditional-page', self::LAST_CHANGE - 86400);
        $controller = $this->answer('/_test/site-page/draw-new?case=conditional-page', self::LAST_CHANGE + 86400);
        $this->assertSame(304, $legacy->status);
        $this->assertSame(304, $controller->status);
        $this->assertSame('', $controller->body);
        foreach (['cache-control', 'vary', 'link'] as $name) {
            $this->assertSame($legacy->lines($name), $controller->lines($name), $name);
        }

        // and a copy that is not current is sent the page, with its date
        $legacy = $this->answer('/_test/site-page/draw-legacy?case=conditional-page', self::LAST_CHANGE + 86400);
        $controller = $this->answer('/_test/site-page/draw-new?case=conditional-page', self::LAST_CHANGE - 86400);
        $this->assertSame(200, $legacy->status);
        $this->assertSame(200, $controller->status);
        $this->assertSame(self::date(self::LAST_CHANGE), $controller->header('Last-Modified'));
        $this->assertSame($legacy->header('Last-Modified'), $controller->header('Last-Modified'));
    }

    public function testAPageWithNoDateIsAlwaysSent(): void
    {
        // a post with no `updated` has no change to compare with: whatever date the client's copy has, the page is sent, by either kind of page
        foreach (['/_test/site-page/draw-legacy', '/_test/site-page/draw-new'] as $page) {
            foreach ([self::LAST_CHANGE - 86400, self::LAST_CHANGE + 86400, self::LAST_CHANGE + 86400 * 3650] as $since) {
                $response = $this->answer($page . '?case=conditional-missing', $since);

                $this->assertSame(200, $response->status, $page . ' ' . $since);
                $this->assertStringContainsString('A drawn page', $response->body);
                $this->assertNull($response->header('Last-Modified'));
            }
        }
    }

    public function testAPendingMessageSurvivesA304AndIsShownOnTheNextPage(): void
    {
        // A 304 draws nothing, so the session's pending message is still there for the next page
        foreach (['legacy' => ['draw-legacy', self::LAST_CHANGE - 86400], 'controller' => ['draw-new', self::LAST_CHANGE + 86400]] as $kind => [$page, $since]) {
            $queued = $this->site()->request('GET', '/_test/site-page/' . $page . '?case=queue-message');
            $cookie = self::sessionCookie($queued);
            $this->assertSame('queued', $queued->body, $kind);

            $current = $this->site()->request('GET', '/_test/site-page/' . $page . '?case=conditional', ['If-Modified-Since' => self::date($since), 'Cookie' => $cookie]);
            $this->assertSame(304, $current->status, $kind);

            $next = $this->site()->request('GET', '/_test/site-page/' . $page . '?case=conditional', ['Cookie' => $cookie]);
            $this->assertSame(200, $next->status, $kind);
            $this->assertStringContainsString('A message to be shown once', $next->body, $kind . ': the message was not used up by the 304');

            $after = $this->site()->request('GET', '/_test/site-page/' . $page . '?case=conditional', ['Cookie' => $cookie]);
            $this->assertStringNotContainsString('A message to be shown once', $after->body, $kind . ': the message is shown once');
        }
    }
}
