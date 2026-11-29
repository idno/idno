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
 * member; each feed is a POST, with the session's form token the lifecycle checks. Core still registers each legacy pattern, held by
 * `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
final class PortabilityController
{
    public function __construct(private readonly PortabilityPages $pages)
    {
    }

    #[Route('/{lead}account/export{slash}', name: 'idno_account_export', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export', accountPage: true)]
    #[IsGranted('ROLE_USER')]
    public function accountExport(PageContext $page): Response
    {
        return $this->pages->accountExport($page);
    }

    #[Route('/{lead}account/export/rss{slash}', name: 'idno_account_export_rss', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export\RSS', accountPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function accountRss(PageContext $page): Response
    {
        return $this->pages->feed($page, true, false);
    }

    #[Route('/{lead}account/export/wxr{slash}', name: 'idno_account_export_wxr', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Export\WXR', accountPage: true, methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function accountWxr(PageContext $page): Response
    {
        return $this->pages->feed($page, true, true);
    }
}
