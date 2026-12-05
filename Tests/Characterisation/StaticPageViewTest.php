<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A static page at its own address (`/pages/<slug>`), over HTTP, on a site of the test's own: the page as Markdown for a request that asks for it,
 * and what a page that forwards its visitors does with the address it was given.
 */
final class StaticPageViewTest extends PrivateSiteTestCase
{
    protected const SHARED_SITE = true;

    protected function seedSharedSite(): void
    {
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
        $this->runInSite(
            '$admin = \Idno\Entities\User::getByHandle(\'ada\');'
            . '$make = static function (string $title, string $body, ?string $forward) use ($admin): void {'
            . '$page = new \IdnoPlugins\StaticPages\StaticPage(); $page->setOwner($admin); $page->setTitle($title); $page->body = $body; $page->category = \'No Category\';'
            . 'if ($forward !== null) { $page->forward_url = $forward; } $page->setAccess(\'PUBLIC\'); $page->save(true); };'
            . '$make(\'About the fixture\', \'<p>The fixture body</p>\', null);'
            . '$make(\'Moved elsewhere\', \'<p>Moved body</p>\', \'https://example.com/elsewhere\');'
            . '$make(\'Scripted forward\', \'<p>Scripted body</p>\', \'javascript:alert(document.domain)\');'
            . 'return true;'
        );
    }

    public function testAPageAskedForAsMarkdownIsMarkdown(): void
    {
        // Catches: a request with `Accept: text/markdown` (or `.md`) getting the HTML page
        foreach ([['/pages/about-the-fixture', ['Accept' => 'text/markdown']], ['/pages/about-the-fixture.md', []]] as [$path, $headers]) {
            $response = $this->site()->request('GET', $path, $headers);

            $this->assertSame(200, $response->status, $path);
            $this->assertStringContainsString('text/markdown', (string) $response->header('Content-Type'), $path);
            $this->assertStringContainsString('The fixture body', $response->body, $path);
            $this->assertStringNotContainsString('<main', $response->body, $path);
        }
        $this->assertStringContainsString('text/html', (string) $this->site()->request('GET', '/pages/about-the-fixture')->header('Content-Type'));
    }

    public function testAPageWithAForwardAddressRedirectsOnlyToAWebAddress(): void
    {
        // Catches: a forward address that is `javascript:` (or any other scheme) sent as the visitor's redirect
        $web = $this->site()->request('GET', '/pages/moved-elsewhere');
        $this->assertSame(302, $web->status);
        $this->assertSame('https://example.com/elsewhere', $web->header('Location'));

        $scripted = $this->site()->request('GET', '/pages/scripted-forward');
        $this->assertNull($scripted->header('Location'));
        $this->assertSame(200, $scripted->status);
        $this->assertStringContainsString('Scripted body', $scripted->body);
    }
}
