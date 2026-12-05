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

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->registerUser('ada');
    }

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
}
