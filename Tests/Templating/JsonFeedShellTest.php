<?php

declare(strict_types=1);

namespace Tests\Templating;

/**
 * The JSON Feed of a page names itself with the page's title, as the other feeds do: a page that has both a title and a description (a tag
 * page, a search) used to be named with its description.
 */
final class JsonFeedShellTest extends RenderedSiteTestCase
{
    protected bool $compareGoldens = false;

    public function testTheFeedIsNamedWithThePagesTitleNotItsDescription(): void
    {
        $this->seedSite();

        $drawn = (string) $this->runInSite(<<<'PHP'
        $uri = '/';
        $_SERVER['REQUEST_URI'] = $uri;
        \Idno\Core\Idno::site()->setCurrentPage(new \Idno\Legacy\BarePage());
        \Idno\Core\Idno::container()->get('request_stack')->push(new \Symfony\Component\HttpFoundation\Request([], [], [], [], [], ['REQUEST_URI' => $uri]));
        $template = clone \Idno\Core\Idno::site()->template();
        $template->setTemplateType('jsonfeed');

        return $template->__(['title' => 'Posts about gardens', 'description' => 'Everything this site says about gardens, in full.', 'items' => []])->draw('shell');
        PHP);

        $feed = json_decode($drawn, true);
        $this->assertIsArray($feed, $drawn);
        $this->assertSame('Posts about gardens', $feed['title']);
    }
}
