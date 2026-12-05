<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * The static pages administration's stylesheet is a file in the plugin's folder that the web server hands out as it is.
 */
final class StaticPagesStylesheetTest extends PrivateSiteTestCase
{
    /**
     * Catches: the static pages administration screen (a table with drag handles) losing its layout because a web server rule keeps a plugin's `css/`
     * file from being served: a visitor's request for the file the admin page links is answered with the CSS.
     */
    public function testThePluginsStylesheetIsServedAsCss(): void
    {
        $css = $this->site()->request('GET', '/IdnoPlugins/StaticPages/css/staticpages.css');

        $this->assertSame(200, $css->status);
        $this->assertStringContainsString('text/css', (string) $css->header('Content-Type'));
        $this->assertStringContainsString('.staticpages-table', $css->body);
    }
}
