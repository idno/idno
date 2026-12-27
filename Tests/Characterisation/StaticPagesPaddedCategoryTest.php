<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * Static pages stored under a category with spaces around its name (an older version stored a renamed category so): they stay in the category in the
 * administration's drag and drop and in the edit form.
 */
final class StaticPagesPaddedCategoryTest extends PrivateSiteTestCase
{
    private const FIRST = '00000000000040008000000000000091';
    private const SECOND = '00000000000040008000000000000092';

    /**
     * Adds an administrator and two static pages whose category has spaces around its name.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
        $this->runInSite(
            '$config = \Idno\Core\Idno::site()->config(); $config->staticPages = ["categories" => "Docs\n Foo "]; $config->save();'
            . '$admin = \Idno\Entities\User::getByHandle(\'ada\');'
            . 'foreach ([[' . $this->literal(self::FIRST) . ', "First", 10], [' . $this->literal(self::SECOND) . ', "Second", 5]] as [$id, $title, $priority]) {'
            . '$page = new \IdnoPlugins\StaticPages\StaticPage(); $page->_id = $id; $page->setOwner($admin); $page->setTitle($title); $page->body = "<p>$title</p>";'
            . '$page->category = " Foo "; $page->priority = $priority; $page->setAccess("PUBLIC"); $page->save(true); }'
            . 'return true;'
        );
    }

    /** @return list<string> the titles of the pages in the category "Foo", in the order shown */
    private function order(): array
    {
        return $this->runInSite('$out = []; foreach (\Idno\Core\Idno::site()->plugins()->get("StaticPages")->getPagesByCategory("Foo") as $p) { $out[] = $p->title; } return $out;');
    }

    /**
     * Catches: dragging a page of a category stored with spaces around its name answering 400 and changing nothing (the page's own category was looked up
     * as it was stored, the list's as it is read).
     */
    public function testAPageInAPaddedCategoryCanBeReordered(): void
    {
        $admin = $this->loginCookie('ada', 'correct-horse-battery-9');
        $this->assertSame(['First', 'Second'], $this->order());
        $page = $this->site()->request('GET', '/admin/staticpages/', ['Cookie' => $admin]);
        $this->assertSame(1, preg_match('/name="__bTk" value="([^"]*)"/', $page->body, $token));

        $answer = $this->site()->request('POST', '/admin/staticpages/reorder/page', ['Cookie' => $admin, 'X-Requested-With' => 'XMLHttpRequest'], ['page' => self::SECOND, 'position' => '0', '__bTk' => $token[1]]);

        $this->assertSame(202, $answer->status);
        $this->assertSame(['Second', 'First'], $this->order());
    }

    /**
     * Catches: opening such a page's form and saving it as it is moving the page to "No Category" (no option of the category list matched the padded name,
     * so the browser submitted the first one).
     */
    public function testSavingAPageInAPaddedCategoryAsItIsKeepsItInItsCategory(): void
    {
        $admin = $this->loginCookie('ada', 'correct-horse-battery-9');
        $form = $this->site()->request('GET', '/staticpage/edit/' . self::FIRST, ['Cookie' => $admin]);
        $this->assertSame(200, $form->status);
        $this->assertSame(1, preg_match('~<option selected>([^<]*)</option>~', $form->body, $selected));
        $this->assertSame('Foo', trim($selected[1]), 'the form shows the page in its category');
        $this->assertSame(1, preg_match('~<form action="([^"]*)" method="post"~', $form->body, $action));

        $answer = $this->site()->request('POST', (string) parse_url(html_entity_decode($action[1]), PHP_URL_PATH), ['Cookie' => $admin], self::formToken($form->body, $action[1]) + [
            'title' => 'First', 'body' => '<p>First</p>', 'category' => trim($selected[1]), 'access' => 'PUBLIC',
        ]);

        $this->assertContains($answer->status, [302, 303]);
        $this->assertSame(['First', 'Second'], $this->order());
    }
}
