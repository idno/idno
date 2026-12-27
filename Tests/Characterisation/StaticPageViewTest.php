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

    /**
     * Seeds three members and five static pages (plain, forwarding, forwarding to a script address, members-only, owner-only), once for the
     * class.
     */
    protected function seedSharedSite(): void
    {
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
        $this->addUser('dee', 'correct-horse-battery-9', null, true);
        $this->addUser('bob', 'correct-horse-battery-9');
        $this->runInSite(
            '$admin = \Idno\Entities\User::getByHandle(\'ada\');'
            . '$make = static function (string $title, string $body, ?string $forward, string $access = \'PUBLIC\') use ($admin): void {'
            . '$page = new \IdnoPlugins\StaticPages\StaticPage(); $page->setOwner($admin); $page->setTitle($title); $page->body = $body; $page->category = \'No Category\';'
            . 'if ($forward !== null) { $page->forward_url = $forward; } $page->setAccess($access === \'OWNER\' ? $admin->getUUID() : $access); $page->save(true); };'
            . '$make(\'About the fixture\', \'<p>The fixture body</p>\', null);'
            . '$make(\'Moved elsewhere\', \'<p>Moved body</p>\', \'https://example.com/elsewhere\');'
            . '$make(\'Scripted forward\', \'<p>Scripted body</p>\', \'javascript:alert(document.domain)\');'
            . '$make(\'Draft of the members\', \'<p>Members body</p>\', null, \'SITE\');'
            . '$make(\'Kept by its owner\', \'<p>Private body</p>\', null, \'OWNER\');'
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

    public function testAPageTheViewerMayNotReadIsTheMissingPageAndNothingOfItIsGivenAway(): void
    {
        // Catches: a page that is not public shown to someone who may not read it, or answered with a refusal that tells them it exists (HTML, HEAD and Markdown alike)
        $member = $this->loginCookie('bob', 'correct-horse-battery-9');
        $admin = $this->loginCookie('dee', 'correct-horse-battery-9');
        $viewers = ['a visitor' => [], 'a member who is not the owner' => ['Cookie' => $member]];
        foreach (['/pages/kept-by-its-owner' => 'Private body', '/pages/draft-of-the-members' => 'Members body'] as $path => $text) {
            foreach ($viewers as $who => $headers) {
                if ($path === '/pages/draft-of-the-members' && $who !== 'a visitor') {
                    continue; // (a page for the members is theirs to read)
                }
                foreach ([['GET', $path, []], ['HEAD', $path, []], ['GET', $path . '.md', []], ['GET', $path, ['Accept' => 'text/markdown']]] as [$method, $address, $extra]) {
                    $answer = $this->site()->request($method, $address, $headers + $extra);
                    $label = $who . ' ' . $method . ' ' . $address . ' ' . json_encode($extra);
                    $this->assertSame(410, $answer->status, $label);
                    $this->assertStringNotContainsString($text, $answer->body, $label);
                    $this->assertStringNotContainsString('Kept by its owner', $answer->body, $label);
                }
            }
        }
        foreach (['/pages/kept-by-its-owner', '/pages/kept-by-its-owner.md'] as $address) {
            $answer = $this->site()->request('GET', $address, ['Cookie' => $admin]);
            $this->assertSame(200, $answer->status, 'an administrator reads ' . $address);
            $this->assertStringContainsString('Private body', $answer->body);
        }
    }

    public function testAFormThatCannotBeSavedIsDrawnAgainWithTheAccessThatWasChosen(): void
    {
        // Catches: a refused save (a category the list does not have) drawn again as a public page, so that sending it on again would publish what was meant for the members
        $admin = $this->loginCookie('dee', 'correct-horse-battery-9');
        $form = $this->site()->request('GET', '/staticpages/edit', ['Cookie' => $admin]);
        $this->assertSame(200, $form->status);
        $this->assertSame(1, preg_match('~<form action="([^"]*)" method="post"~', $form->body, $action));
        $answer = $this->site()->request('POST', (string) parse_url(html_entity_decode($action[1]), PHP_URL_PATH), ['Cookie' => $admin], self::formToken($form->body, $action[1]) + [
            'title' => 'Never saved', 'body' => 'Typed body', 'category' => 'No such category', 'access' => 'SITE',
        ]);
        $this->assertSame(400, $answer->status);
        $this->assertMatchesRegularExpression('~name="access"[^>]*value="SITE"~', $answer->body);
        $this->assertStringContainsString('Typed body', $answer->body);
    }
}
