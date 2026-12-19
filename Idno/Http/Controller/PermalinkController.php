<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Permalink\PermalinkPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\RoutedByLegacyTable;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * A post's permalink: the page every content type's address shows its posts at (and the `/view/<id>` address). It has no `#[Route]`: the content types,
 * and the plugins, register their own patterns for the page `Idno\Pages\Entity\View` when the site boots (a post's own address, `/YYYY/<slug>`, is one
 * fixed layout). The route table says which requests are the permalink's, and hands them to this action (`#[RoutedByLegacyTable]`): the class
 * `Idno\Pages\Entity\View` is no page, only the name the patterns are registered under, and names this action.
 */
#[AsController]
final class PermalinkController
{
    public function __construct(private readonly PermalinkPages $pages)
    {
    }

    /**
     * Shows a post at its own address, in the form the request asks for (HTML, JSON, Markdown and so on). A post that is not there, or that the viewer may
     * not read, is the site's 404 page. A POST to the address saves the post's form into it, and a DELETE deletes the post, for a member who may edit it
     * (both with the form token, which the page's lifecycle asks for).
     */
    #[SitePage(name: 'Idno\Pages\Entity\View', methods: ['GET', 'POST', 'DELETE'], markdownPermalink: true)]
    #[RoutedByLegacyTable(route: 'idno_permalink')]
    public function view(PageContext $page): Response
    {
        return match ($page->request()->getMethod()) {
            'POST' => $this->pages->save($page),
            'DELETE' => $this->pages->delete($page),
            default => $this->pages->view($page),
        };
    }

    /**
     * A post's address in a layout the site no longer has: sent permanently to the address the post has.
     */
    #[SitePage(name: 'Idno\Legacy\Placeholder\PermalinkOtherLayout')]
    #[RoutedByLegacyTable(route: 'idno_permalink_other_layout')]
    public function otherLayout(PageContext $page): Response
    {
        return $this->pages->otherLayout($page);
    }
}
