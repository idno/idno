<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\ExtensionPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administration pages that switch code on and off, the plugins and the themes. The class asks for an administrator, so every action does (a browser
 * session: a signed API request is never one), and each is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as
 * HTML. A page that reads and a page that saves are two actions on one address, the one that reads declared first. Core still registers each legacy
 * pattern, held by `Idno\Legacy\ControllerRoute`, so that the legacy router's rules decide what a plugin's registration does to it.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class ExtensionsController
{
    public function __construct(private readonly ExtensionPages $pages)
    {
    }

    /**
     * The plugins page, with a button to enable or disable each plugin.
     */
    #[Route('/{lead}admin/plugins{slash}', name: 'idno_admin_plugins', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Plugins', settingsPage: true)]
    public function plugins(PageContext $page): Response
    {
        return $this->pages->plugins($page);
    }

    /**
     * Enables or disables one plugin. The page's script sends it and reads the JSON answer. A POST with the form token.
     */
    #[Route('/{lead}admin/plugins{slash}', name: 'idno_admin_plugins_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Plugins', settingsPage: true, methods: ['POST'])]
    public function savePlugin(PageContext $page): Response
    {
        return $this->pages->savePlugin($page);
    }

    /**
     * The themes page, with the active theme first and a button to choose each of the others.
     */
    #[Route('/{lead}admin/themes{slash}', name: 'idno_admin_themes', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Themes', settingsPage: true)]
    public function themes(PageContext $page): Response
    {
        return $this->pages->themes($page);
    }

    /**
     * Chooses a theme and goes back to the themes page. A POST with the form token.
     */
    #[Route('/{lead}admin/themes{slash}', name: 'idno_admin_themes_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Themes', settingsPage: true, methods: ['POST'])]
    public function saveTheme(PageContext $page): Response
    {
        return $this->pages->saveTheme($page);
    }
}
