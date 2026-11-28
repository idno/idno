<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\AdminPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administration pages under `/admin/` that core serves from a controller. Every action asks for an administrator (a browser session: a signed
 * API request is never one) and is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as HTML. A page that
 * reads and a page that saves are two actions on one address, the one that reads declared first. Core still registers each legacy pattern, held by
 * `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
final class AdminController
{
    public function __construct(private readonly AdminPages $pages)
    {
    }

    #[Route('/{lead}admin/about{slash}', name: 'idno_admin_about', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\About', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function about(PageContext $page): Response
    {
        return $this->pages->about($page);
    }

    #[Route('/{lead}admin/dependencies{slash}', name: 'idno_admin_dependencies', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Dependencies', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function dependencies(PageContext $page): Response
    {
        return $this->pages->dependencies($page);
    }

    #[Route('/{lead}admin/welcome{slash}', name: 'idno_admin_welcome', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Welcome', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function welcome(PageContext $page): Response
    {
        return $this->pages->welcome($page);
    }

    #[Route('/{lead}admin/statistics{slash}', name: 'idno_admin_statistics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Statistics', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function statistics(PageContext $page): Response
    {
        return $this->pages->statistics($page);
    }

    #[Route('/{lead}admin/diagnostics{slash}', name: 'idno_admin_diagnostics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Diagnostics', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function diagnostics(PageContext $page): Response
    {
        return $this->pages->diagnostics($page);
    }
}
