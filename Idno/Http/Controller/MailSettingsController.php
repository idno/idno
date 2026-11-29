<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\MailSettingsPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administration pages for the site's mail: the settings form and the test mail. The class asks for an administrator, so every action does (a browser
 * session: a signed API request is never one), and each is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as
 * HTML. The form that reads and the form that saves are two actions on one address, the one that reads declared first; the test mail is a POST only. Core
 * still registers each legacy pattern, held by `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class MailSettingsController
{
    public function __construct(private readonly MailSettingsPages $pages)
    {
    }

    #[Route('/{lead}admin/email{slash}', name: 'idno_admin_email', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Email', settingsPage: true)]
    public function form(PageContext $page): Response
    {
        return $this->pages->form($page);
    }

    #[Route('/{lead}admin/email{slash}', name: 'idno_admin_email_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Email', settingsPage: true, methods: ['POST'])]
    public function save(PageContext $page): Response
    {
        return $this->pages->save($page);
    }

    #[Route('/{lead}admin/emailtest{slash}', name: 'idno_admin_emailtest', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\EmailTest', settingsPage: true, methods: ['POST'])]
    public function sendTest(PageContext $page): Response
    {
        return $this->pages->sendTest($page);
    }
}
