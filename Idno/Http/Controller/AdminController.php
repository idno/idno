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
 * The administration pages under `/admin/` that core serves from a controller (the site settings and the home page settings save by POST). The class asks for an administrator, so every action does (a browser session:
 * a signed API request is never one; an action that asks for more says so itself), and each is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as HTML. A page that
 * reads and a page that saves are two actions on one address, the one that reads declared first. Core still registers each legacy pattern, held by
 * `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    public function __construct(private readonly AdminPages $pages)
    {
    }

    #[Route('/{lead}admin{slash}', name: 'idno_admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Home', settingsPage: true)]
    public function home(PageContext $page): Response
    {
        return $this->pages->home($page);
    }

    #[Route('/{lead}admin{slash}', name: 'idno_admin_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Home', settingsPage: true, methods: ['POST'])]
    public function saveHome(PageContext $page): Response
    {
        return $this->pages->saveHome($page);
    }

    #[Route('/{lead}admin/homepage{slash}', name: 'idno_admin_homepage', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Homepage', settingsPage: true)]
    public function homepage(PageContext $page): Response
    {
        return $this->pages->homepage($page);
    }

    #[Route('/{lead}admin/homepage{slash}', name: 'idno_admin_homepage_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Homepage', settingsPage: true, methods: ['POST'])]
    public function saveHomepage(PageContext $page): Response
    {
        return $this->pages->saveHomepage($page);
    }

    #[Route('/{lead}admin/about{slash}', name: 'idno_admin_about', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\About', settingsPage: true)]
    public function about(PageContext $page): Response
    {
        return $this->pages->about($page);
    }

    #[Route('/{lead}admin/version{slash}', name: 'idno_admin_version', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Version', settingsPage: true)]
    public function version(PageContext $page): Response
    {
        return $this->pages->version($page);
    }

    #[Route('/{lead}admin/dependencies{slash}', name: 'idno_admin_dependencies', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Dependencies', settingsPage: true)]
    public function dependencies(PageContext $page): Response
    {
        return $this->pages->dependencies($page);
    }

    #[Route('/{lead}admin/welcome{slash}', name: 'idno_admin_welcome', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Welcome', settingsPage: true)]
    public function welcome(PageContext $page): Response
    {
        return $this->pages->welcome($page);
    }

    #[Route('/{lead}admin/statistics{slash}', name: 'idno_admin_statistics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Statistics', settingsPage: true)]
    public function statistics(PageContext $page): Response
    {
        return $this->pages->statistics($page);
    }

    #[Route('/{lead}admin/diagnostics{slash}', name: 'idno_admin_diagnostics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Diagnostics', settingsPage: true)]
    public function diagnostics(PageContext $page): Response
    {
        return $this->pages->diagnostics($page);
    }
}
