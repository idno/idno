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
 * The administration pages under `/admin/` that core serves from a controller (the site settings save by POST). The class asks for an administrator, so every action does (a browser session:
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

    /**
     * The site settings form: name, summary, language, home page and the other choices that apply to the whole site.
     */
    #[Route('/{lead}admin{slash}', name: 'idno_admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Home', settingsPage: true)]
    public function home(PageContext $page): Response
    {
        return $this->pages->home($page);
    }

    /**
     * Saves the site settings form and goes back to it. A POST with the form token.
     */
    #[Route('/{lead}admin{slash}', name: 'idno_admin_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Home', settingsPage: true, methods: ['POST'])]
    public function saveHome(PageContext $page): Response
    {
        return $this->pages->saveHome($page);
    }

    /**
     * A page that says what Idno is and which release the site runs.
     */
    #[Route('/{lead}admin/about{slash}', name: 'idno_admin_about', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\About', settingsPage: true)]
    public function about(PageContext $page): Response
    {
        return $this->pages->about($page);
    }

    /**
     * Tells whether a newer release of Idno exists, as JSON for the script of the About page and the administration home.
     */
    #[Route('/{lead}admin/version{slash}', name: 'idno_admin_version', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Version', settingsPage: true)]
    public function version(PageContext $page): Response
    {
        return $this->pages->version($page);
    }

    /**
     * The page a site's installer lands on once the site is ready, with what to do next. It changes nothing.
     */
    #[Route('/{lead}admin/welcome{slash}', name: 'idno_admin_welcome', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Welcome', settingsPage: true)]
    public function welcome(PageContext $page): Response
    {
        return $this->pages->welcome($page);
    }

    /**
     * The site's statistics: the page, or for a script's request the report as JSON.
     */
    #[Route('/{lead}admin/statistics{slash}', name: 'idno_admin_statistics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Statistics', settingsPage: true)]
    public function statistics(PageContext $page): Response
    {
        return $this->pages->statistics($page);
    }

    /**
     * The diagnostics page with quick checks of the server, or for a script's request the detailed report as plain text.
     */
    #[Route('/{lead}admin/diagnostics{slash}', name: 'idno_admin_diagnostics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Diagnostics', settingsPage: true)]
    public function diagnostics(PageContext $page): Response
    {
        return $this->pages->diagnostics($page);
    }
}
