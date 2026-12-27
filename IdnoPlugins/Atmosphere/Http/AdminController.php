<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Atmosphere\Service\SyncSettings;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page (`/admin/atmosphere/`): one switch, whether members of the site may connect their own AT Protocol accounts and have
 * their posts saved there. Administrators only; the form token is asked for by the page's lifecycle.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    /** Takes the services the administrator's page draws, translates, saves the switch and redirects with. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly SyncSettings $settings,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * The administrator's switch for syncing: shows whether it is on, and saves it on a POST unless the site's configuration fixes it.
     */
    #[Route('/{lead}admin/atmosphere{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        if ($page->request()->isMethod('POST')) {
            if ($this->settings->isFixed()) {
                $this->messages->addError(htmlspecialchars($this->translation->translate("This setting is fixed by the site's configuration."), ENT_QUOTES));
            } else {
                $enabled = !in_array($page->text('sync_enabled'), ['', '0'], true);
                $this->settings->save($enabled);
                $this->messages->add(htmlspecialchars($enabled
                    ? $this->translation->translate('Syncing to the Atmosphere is on for this site. Members can now connect their accounts from their account settings.')
                : $this->translation->translate('Syncing to the Atmosphere is off.'), ENT_QUOTES));
            }

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/atmosphere/');
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Atmosphere'),
            'body' => $this->renderer->template('atmosphere/admin/settings', [
                'sync_enabled' => $this->settings->enabled(),
                'fixed' => $this->settings->isFixed(),
            ]),
        ]);
    }
}
