<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The stylesheet the Styles plugin serves (`/styles/site/`) and the link to it in every page's head, over HTTP on a site of the test's own.
 */
final class StylesStylesheetTest extends PrivateSiteTestCase
{
    use LogsIn;

    private string $admin = '';

    /**
     * Signs in the administrator Ada and keeps her session cookie.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->registerUser('ada');
    }

    /**
     * Saves the stylesheet text through the admin styles page as the administrator and checks the page redirects.
     */
    private function save(string $css): void
    {
        $page = $this->site()->request('GET', '/admin/styles/', ['Cookie' => $this->admin]);
        $this->assertSame(200, $page->status);
        $answer = $this->site()->request('POST', '/admin/styles/', ['Cookie' => $this->admin], self::formToken($page->body, '/admin/styles/') + ['css' => $css]);
        $this->assertSame(302, $answer->status);
    }

    /** The version the head of the home page puts on the link to the stylesheet. */
    private function linkedVersion(): string
    {
        $home = $this->site()->request('GET', '/', ['Cookie' => $this->admin]);
        $this->assertSame(1, preg_match('~styles/site/\?v=([0-9a-f]+)"~', $home->body, $found), 'the head links the stylesheet with its version');

        return $found[1];
    }

    /**
     * A browser that already has the stylesheet is told so, and downloads nothing. Catches: every page view downloading the whole stylesheet again.
     */
    public function testAnUnchangedStylesheetIsAnsweredNotModified(): void
    {
        $this->save('body { color: #123456; }');

        $first = $this->site()->request('GET', '/styles/site/');
        $this->assertSame(200, $first->status);
        $this->assertSame('body { color: #123456; }', $first->body);
        $etag = $first->header('ETag');
        $this->assertNotNull($etag, 'the stylesheet has an ETag');
        $this->assertStringContainsString('max-age=300', (string) $first->header('Cache-Control'));
        $this->assertStringContainsString('text/css', (string) $first->header('Content-Type'));
        $this->assertSame('nosniff', $first->header('X-Content-Type-Options'), 'a browser never reads the stylesheet as anything but CSS');

        $again = $this->site()->request('GET', '/styles/site/', ['If-None-Match' => $etag]);
        $this->assertSame(304, $again->status);
        $this->assertSame('', $again->body);
    }

    /**
     * An administrator's new CSS reaches the visitors' pages at once even though the stylesheet may be kept for five minutes: the page's link changes
     * with the CSS, and a copy kept from the old CSS is not called current. Catches: a change hidden by the cache.
     */
    public function testSavingNewCssChangesTheLinkedAddress(): void
    {
        $this->save('body { color: #111111; }');
        $before = $this->linkedVersion();
        $oldEtag = (string) $this->site()->request('GET', '/styles/site/')->header('ETag');

        $this->save('body { color: #222222; }');

        $this->assertNotSame($before, $this->linkedVersion(), 'the link names the new stylesheet');
        $new = $this->site()->request('GET', '/styles/site/', ['If-None-Match' => $oldEtag]);
        $this->assertSame(200, $new->status, 'a copy of the old CSS is not current');
        $this->assertSame('body { color: #222222; }', $new->body);
    }

    /**
     * The 304 is still the answer for the cache: a browser that is told "not modified" keeps its copy for another five minutes only if the 304
     * says so. Catches: a 304 with no ETag or Cache-Control, which would make the browser ask again on every view.
     */
    public function testTheNotModifiedAnswerKeepsItsCaching(): void
    {
        $this->save('body { color: #123456; }');
        $etag = (string) $this->site()->request('GET', '/styles/site/')->header('ETag');

        $again = $this->site()->request('GET', '/styles/site/', ['If-None-Match' => $etag]);

        $this->assertSame(304, $again->status);
        $this->assertSame($etag, $again->header('ETag'));
        $this->assertStringContainsString('max-age=300', (string) $again->header('Cache-Control'));
        $this->assertNotNull($again->header('Expires'));
    }

    /**
     * A browser or proxy may send several validators, or `*`. Catches: a copy that is current being sent again because the request named more than
     * one version, and a changed stylesheet being called current because the list held the old one.
     */
    public function testIfNoneMatchMayHoldSeveralValuesOrAny(): void
    {
        $this->save('body { color: #123456; }');
        $etag = (string) $this->site()->request('GET', '/styles/site/')->header('ETag');

        $this->assertSame(304, $this->site()->request('GET', '/styles/site/', ['If-None-Match' => '"an-old-one", ' . $etag])->status);
        $this->assertSame(304, $this->site()->request('GET', '/styles/site/', ['If-None-Match' => '*'])->status);
        $this->assertSame(200, $this->site()->request('GET', '/styles/site/', ['If-None-Match' => '"an-old-one", "another"'])->status);
    }

    /**
     * A HEAD request has the headers of the GET and no body, and is answered 304 as the GET is. Catches: a cache that revalidates with HEAD
     * downloading the stylesheet or being told it changed.
     */
    public function testAHeadRequestIsAnsweredLikeTheGet(): void
    {
        $this->save('body { color: #123456; }');
        $etag = (string) $this->site()->request('GET', '/styles/site/')->header('ETag');

        $head = $this->site()->request('HEAD', '/styles/site/');
        $this->assertSame(200, $head->status);
        $this->assertSame($etag, $head->header('ETag'));
        $this->assertSame('', $head->body);
        $this->assertSame(304, $this->site()->request('HEAD', '/styles/site/', ['If-None-Match' => $etag])->status);
    }
}
