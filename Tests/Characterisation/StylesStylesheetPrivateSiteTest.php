<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The stylesheet of a private site (a walled garden): a visitor who is not signed in is shown the sign-in page, so the stylesheet is served to them too
 * (the page would be unstyled otherwise); it holds only what the administrator typed for the whole site, and the visitor can see the sign-in page it
 * styles, so it may be kept by a cache as on an open site.
 */
final class StylesStylesheetPrivateSiteTest extends PrivateSiteTestCase
{
    use LogsIn;

    /** Starts the site as a private (walled garden) site. */
    protected function siteEnvironment(): array
    {
        return ['IDNO_WALLED_GARDEN' => '1'];
    }

    /**
     * Catches: the sign-in page of a private site being unstyled, or the stylesheet being refused to a visitor with an answer a cache may keep.
     */
    public function testAVisitorOfAPrivateSiteIsServedTheStylesheet(): void
    {
        $admin = $this->registerUser('ada');
        $page = $this->site()->request('GET', '/admin/styles/', ['Cookie' => $admin]);
        $this->site()->request('POST', '/admin/styles/', ['Cookie' => $admin], self::formToken($page->body, '/admin/styles/') + ['css' => 'body { color: #123456; }']);

        $visitor = $this->site()->request('GET', '/styles/site/');

        $this->assertSame(200, $visitor->status);
        $this->assertSame('body { color: #123456; }', $visitor->body);
        $this->assertNotNull($visitor->header('ETag'));
    }
}
