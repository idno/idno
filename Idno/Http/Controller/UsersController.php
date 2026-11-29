<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\UserPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's Users page. The class asks for an administrator, so every action does (a browser session: a signed API request is never one), and
 * the page is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as HTML. The page that reads and the form that
 * acts are two actions on one address, the one that reads declared first. Core still registers the legacy pattern, held by `Idno\Legacy\ControllerRoute`,
 * so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class UsersController
{
    public function __construct(private readonly UserPages $pages)
    {
    }

    #[Route('/{lead}admin/users{slash}', name: 'idno_admin_users', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Users', settingsPage: true)]
    public function list(PageContext $page): Response
    {
        return $this->pages->list($page);
    }

    #[Route('/{lead}admin/users{slash}', name: 'idno_admin_users_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Users', settingsPage: true, methods: ['POST'])]
    public function act(PageContext $page): Response
    {
        return $this->pages->act($page);
    }
}
