<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Video\Service\VideoSettings;
use IdnoPlugins\Video\VideoUrl;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Video settings (`/admin/video`): whether videos on PeerTube and Loops sites, which run on any host, may be posted and played, and the hosts that may
 * not. Administrators only; the form token is asked for by the page's lifecycle.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class SettingsController
{
    /**
     * Keeps the services the video settings page uses to read and save the settings and answer.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly VideoSettings $settings,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Shows the video settings on a GET. A POST saves whether open services are allowed and which hosts are blocked, unless the site's configuration fixes them, and goes back to the form.
     */
    #[Route('/{lead}admin/video{slash}', name: 'settings', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Video\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        if ($page->request()->isMethod('POST')) {
            if ($this->settings->isFixed()) {
                $this->messages->addError(htmlspecialchars($this->translation->translate("These settings are fixed by the site's configuration."), ENT_QUOTES));
            } else {
                $this->settings->save($page->text('video_open_services') !== '', VideoSettings::cleanHosts($page->text('video_blocked_hosts')));
                $this->messages->add(htmlspecialchars($this->translation->translate('Your video settings were saved.'), ENT_QUOTES));
            }

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/video/');
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Video'),
            'body' => $this->renderer->templateOnACopy('video/admin', [
                'url' => $this->addresses->displayUrl() . 'admin/video/',
                'open' => $this->settings->openServicesAllowed(),
                'blocked' => $this->settings->blockedHosts(),
                'fixed' => $this->settings->isFixed(),
                'services' => implode(', ', VideoUrl::supportedServices(true)),
            ]),
        ]);
    }
}
