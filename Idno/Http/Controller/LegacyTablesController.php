<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\LegacyTablesPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page of what an upgrade from Idno 1.x left behind: the renamed 1.x tables, the rows that could not be carried over, and the
 * deletion of the tables. The class asks for an administrator, so both actions do; reading and deleting are two actions on one address, the one that
 * reads declared first. Core still registers the legacy pattern, held by `Idno\Legacy\ControllerRoute`.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class LegacyTablesController
{
    public function __construct(private readonly LegacyTablesPages $pages)
    {
    }

    /**
     * Lists what an upgrade from Idno 1.x left behind: the renamed 1.x tables and the rows that could not be carried over. It changes nothing.
     */
    #[Route('/{lead}admin/legacytables{slash}', name: 'idno_admin_legacytables', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\LegacyTables', settingsPage: true)]
    public function show(PageContext $page): Response
    {
        return $this->pages->show($page);
    }

    /**
     * Deletes the leftover 1.x tables, once the administrator has confirmed. A POST with the form token.
     */
    #[Route('/{lead}admin/legacytables{slash}', name: 'idno_admin_legacytables_delete', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\LegacyTables', settingsPage: true, methods: ['POST'])]
    public function delete(PageContext $page): Response
    {
        return $this->pages->delete($page);
    }
}
