<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Account\AccountPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Security\SitePermission;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The member's own account pages. The class asks for a signed-in member the site lets write, so every action does (a signed API request never gets this
 * far: these are account pages, which an API key must not change). The form that reads and the form that saves are two actions on one address, the one
 * that reads declared first. Core still registers each legacy pattern, held by `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide
 * what a plugin's registration does to it.
 */
#[AsController]
#[IsGranted(SitePermission::WRITE)]
final class AccountController
{
    public function __construct(private readonly AccountPages $pages)
    {
    }

    #[Route('/{lead}account/settings{slash}', name: 'idno_account_settings', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings', accountPage: true)]
    public function settings(PageContext $page): Response
    {
        return $this->pages->settings($page);
    }

    #[Route('/{lead}account/settings/tools{slash}', name: 'idno_account_tools', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings\Tools', accountPage: true)]
    public function tools(PageContext $page): Response
    {
        return $this->pages->tools($page);
    }

    #[Route('/{lead}account/settings/tools{slash}', name: 'idno_account_tools_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings\Tools', accountPage: true, methods: ['POST'])]
    public function saveTools(PageContext $page): Response
    {
        return $this->pages->saveTools($page);
    }

    #[Route('/{lead}account/settings/following{slash}', name: 'idno_account_following', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings\Following', accountPage: true)]
    public function following(PageContext $page): Response
    {
        return $this->pages->following($page);
    }

    #[Route('/{lead}account/settings{slash}', name: 'idno_account_settings_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Account\Settings', accountPage: true, methods: ['POST'])]
    public function saveSettings(PageContext $page): Response
    {
        return $this->pages->saveSettings($page);
    }
}
