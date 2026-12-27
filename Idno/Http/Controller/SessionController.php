<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Session\SessionPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The login page (`/session/login`: the form for a GET, signing in for a POST) and the logout (`/session/logout`, a POST). Both POSTs need the session's
 * form token, which the page's lifecycle checks.
 */
#[AsController]
final class SessionController
{
    /** Takes the pages that draw the login form, sign a member in and sign them out. */
    public function __construct(private readonly SessionPages $pages)
    {
    }

    /**
     * The sign-in page: the form for a GET, and signing in for a POST. Open to everyone, including visitors of a private site.
     */
    #[Route('/{lead}session/login{slash}', name: 'idno_login', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'Idno\Pages\Session\Login', publicOnPrivateSite: true, methods: ['GET', 'POST'])]
    public function login(PageContext $page): Response
    {
        return $page->request()->isMethod('POST') ? $this->pages->signIn($page) : $this->pages->login($page);
    }

    /**
     * Signs the member out. A POST with the form token.
     */
    #[Route('/{lead}session/logout{slash}', name: 'idno_logout', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Session\Logout', methods: ['POST'])]
    public function logout(PageContext $page): Response
    {
        return $this->pages->logout($page);
    }
}
