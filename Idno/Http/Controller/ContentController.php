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
use Symfony\Component\Routing\Attribute\Route;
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
    /**
     * Keeps the service that draws and handles the content pages.
     */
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

    /**
     * Deletes the post the address names. A POST with the form token, for a member who may edit that post.
     */
    #[SitePage(name: 'Idno\Pages\Entity\Delete', methods: ['POST'])]
    #[RoutedByLegacyTable(route: 'idno_content_delete')]
    #[IsGranted(SitePermission::WRITE)]
    public function delete(PageContext $page): Response
    {
        return $this->pages->delete($page, (string) ($page->arguments()[0] ?? ''));
    }

    /**
     * The form of any post by its id, drawn by the post itself. No gate of its own: a visitor, and a member who may not edit the post, are sent on by the
     * page, as the legacy page sent them.
     */
    #[Route('/{lead}edit/{id}{slash}', name: 'idno_entity_edit', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Entity\Edit')]
    public function editAny(PageContext $page, string $id): Response
    {
        return $this->pages->editAny($page, $id);
    }

    /**
     * The delete of any post by its id, an account included (which only an administrator's session may delete: `PostDeletion`).
     */
    #[Route('/{lead}delete/{id}{slash}', name: 'idno_entity_delete', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Entity\Delete', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function deleteAny(PageContext $page, string $id): Response
    {
        return $this->pages->deleteAny($page, $id);
    }

    /**
     * The removal of one file from a post.
     */
    #[Route('/{lead}attachment/{id}/{file}{slash}', name: 'idno_attachment_delete', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+', 'file' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Entity\Attachment\Delete', methods: ['POST'])]
    #[IsGranted(SitePermission::WRITE)]
    public function deleteAttachment(PageContext $page, string $id, string $file): Response
    {
        return $this->pages->deleteAttachment($page, $id, $file);
    }

    /**
     * What the check-in form asks for the place at a position, when the member asks for it. Open to a member the site lets write, as the check-in's own pages are.
     */
    #[Route('/{lead}service/geo/geocoder{slash}', name: 'idno_geocoder', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Service\Geo\Geocoder')]
    #[IsGranted(SitePermission::WRITE)]
    public function geocode(PageContext $page): Response
    {
        return $this->pages->geocode($page);
    }

    /**
     * The share bookmarklet's page: a member arrives with an address (and maybe words) to share, and is sent to the form of the kind of post that fits,
     * at the form's own address, with what was found in its query. Any member; the form asks for the right to write.
     */
    #[Route('/{lead}share{slash}', name: 'idno_share', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Entity\Share')]
    #[IsGranted('ROLE_USER')]
    public function share(PageContext $page): Response
    {
        return $this->pages->share($page);
    }
}
