<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Account\FollowPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Security\SitePermission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The follow bookmarklet: the page that offers the people a page describes, and the form that follows one. The class asks for a signed-in member the site
 * lets write, so every action does (a signed API request never gets this far: these are account pages). Core still registers the legacy pattern, held by
 * `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
#[IsGranted(SitePermission::WRITE)]
final class FollowController
{
    public function __construct(private readonly FollowPages $pages)
    {
    }

    #[Route('/{lead}account/settings/following/bookmarklet{slash}', name: 'idno_account_bookmarklet', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings\Following\Bookmarklet', accountPage: true)]
    public function profiles(PageContext $page): Response
    {
        return $this->pages->profiles($page);
    }

    #[Route('/{lead}account/settings/following/bookmarklet{slash}', name: 'idno_account_bookmarklet_follow', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings\Following\Bookmarklet', accountPage: true, methods: ['POST'])]
    public function follow(PageContext $page): Response
    {
        return $this->pages->follow($page);
    }
}
