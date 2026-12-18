<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Portability\PortabilityPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The pages for taking a site's content out. A member's export page and its two feeds are account pages (a signed API request is refused) that ask for a
 * member; the administrator's export page, the start of a full archive, its two feeds and the import page are settings pages that ask for an administrator (a browser
 * session: a signed API request is never one). Each gate is the action's, because the two kinds share the class. Each feed and the start are POSTs, with the
 * session's form token the lifecycle checks; the start's address answers a GET with a redirect to the export page. Core still registers each legacy pattern, held by
 * `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
final class PortabilityController
{
    public function __construct(private readonly PortabilityPages $pages)
    {
    }

    /**
     * A member's export page, with a form for each of the two feeds (RSS and WordPress). Any signed-in member may open it.
     */
    #[Route('/{lead}account/export{slash}', name: 'idno_account_export', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export', accountPage: true)]
    #[IsGranted('ROLE_USER')]
    public function accountExport(PageContext $page): Response
    {
        return $this->pages->accountExport($page);
    }

    /**
     * Sends a member's own posts as an RSS download. A POST with the form token, for a signed-in member.
     */
    #[Route('/{lead}account/export/rss{slash}', name: 'idno_account_export_rss', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export\RSS', accountPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function accountRss(PageContext $page): Response
    {
        return $this->pages->feed($page, true, false);
    }

    /**
     * Sends a member's own posts as a WordPress (WXR) download. A POST with the form token, for a signed-in member.
     */
    #[Route('/{lead}account/export/wxr{slash}', name: 'idno_account_export_wxr', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export\WXR', accountPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function accountWxr(PageContext $page): Response
    {
        return $this->pages->feed($page, true, true);
    }

    /**
     * The administrator's export page: the feed forms, the button that starts a full archive, and the archive once it is made.
     */
    #[Route('/{lead}admin/export{slash}', name: 'idno_admin_export', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function adminExport(PageContext $page): Response
    {
        return $this->pages->adminExport($page);
    }

    /**
     * Answers a GET of the address the archive is started from by sending the administrator to the export page. Starting an archive is the POST.
     */
    #[Route('/{lead}admin/export/generate{slash}', name: 'idno_admin_export_generate', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\Generate', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function generateRedirect(PageContext $page): Response
    {
        return $this->pages->generateRedirect($page);
    }

    /**
     * Starts a full archive of the site and sends the administrator back to the export page, with a message about what happened. A POST with the form token.
     */
    #[Route('/{lead}admin/export/generate{slash}', name: 'idno_admin_export_start', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\Generate', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function startExport(PageContext $page): Response
    {
        return $this->pages->startExport($page);
    }

    /**
     * Sends every member's posts as an RSS download. A POST with the form token, for an administrator.
     */
    #[Route('/{lead}admin/export/rss{slash}', name: 'idno_admin_export_rss', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\RSS', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminRss(PageContext $page): Response
    {
        return $this->pages->feed($page, false, false);
    }

    /**
     * Sends every member's posts as a WordPress (WXR) download. A POST with the form token, for an administrator.
     */
    #[Route('/{lead}admin/export/wxr{slash}', name: 'idno_admin_export_wxr', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Export\WXR', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminWxr(PageContext $page): Response
    {
        return $this->pages->feed($page, false, true);
    }

    /**
     * The administrator's import page, with a form for a WordPress file and one for a Blogger file.
     */
    #[Route('/{lead}admin/import{slash}', name: 'idno_admin_import', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Import', settingsPage: true)]
    #[IsGranted('ROLE_ADMIN')]
    public function adminImport(PageContext $page): Response
    {
        return $this->pages->import($page);
    }

    /**
     * Takes an uploaded WordPress or Blogger export and starts importing it. A POST with the form token, for an administrator.
     */
    #[Route('/{lead}admin/import{slash}', name: 'idno_admin_import_upload', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Import', settingsPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function adminImportUpload(PageContext $page): Response
    {
        return $this->pages->upload($page);
    }
}
