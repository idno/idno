<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Content\ContentPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\RoutedByLegacyTable;
use Idno\Http\Page\SitePage;
use Idno\Security\SitePermission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The form and the delete of every content type that registers its addresses with `PageHandler::addContentEditRoute()` and `addContentDeleteRoute()` (the bundled ones, and a plugin's that
 * opts in). They have no `#[Route]`: a content type's addresses are registered by its plugin when the site boots, so the legacy route table says which requests
 * are these pages' and hands them to these actions (`#[RoutedByLegacyTable]`); the placeholders the plugins register (`ContentEdit`, `ContentDelete`) name them.
 * Both ask that the member may write, as the content types' own pages did.
 */
#[AsController]
final class ContentController
{
    public function __construct(private readonly ContentPages $pages)
    {
    }

    /**
     * A content type's form (GET) and its save (POST), at one address: a routed address names one action.
     */
    #[SitePage(name: 'Idno\Pages\Entity\Edit', methods: ['GET', 'POST'])]
    #[RoutedByLegacyTable(route: 'idno_content_edit')]
    #[IsGranted(SitePermission::WRITE)]
    public function edit(PageContext $page): Response
    {
        $id = (string) ($page->arguments()[0] ?? '');
        $id = $id === '' ? null : $id;

        return $page->request()->getRealMethod() === 'POST' ? $this->pages->save($page, $id) : $this->pages->form($page, $id);
    }

    #[SitePage(name: 'Idno\Pages\Entity\Delete', methods: ['POST'])]
    #[RoutedByLegacyTable(route: 'idno_content_delete')]
    #[IsGranted(SitePermission::WRITE)]
    public function delete(PageContext $page): Response
    {
        return $this->pages->delete($page, (string) ($page->arguments()[0] ?? ''));
    }
}
