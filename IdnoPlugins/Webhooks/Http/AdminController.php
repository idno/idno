<?php

declare(strict_types=1);

namespace IdnoPlugins\Webhooks\Http;

use Idno\Config\SiteSettings;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Webhooks\Service\WebhookList;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page for the site's webhooks: the form, and the save, which goes back to the form. The hooks are the stored setting
 * `webhook_syndication`, a list of an address and a title each. The address of a hook is a secret (the path of one is the key of the service), so the
 * form is drawn on a copy of the page's template and the addresses are no variable of the page.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    private const SETTING = 'webhook_syndication';

    /**
     * Takes what draws pages, the site settings that hold the hooks, the translator, the session's messages and the site's addresses.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly SiteSettings $settings,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Shows the list of webhooks on a GET, and saves it on a POST and goes back to the form.
     */
    #[Route('/{lead}admin/webhooks{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Webhooks\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        return $page->request()->isMethod('POST') ? $this->save($page) : $this->form($page);
    }

    /**
     * Draws the form listing the stored webhooks.
     */
    private function form(PageContext $page): Response
    {
        $webhooks = $this->settings->get(self::SETTING);

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Webhooks'),
            'body' => $this->renderer->templateOnACopy('webhooks/admin/home', ['webhooks' => is_array($webhooks) ? $webhooks : []]),
        ]);
    }

    /**
     * Saves the submitted hooks unless the setting is fixed by the site's configuration, reports each refused address, and redirects back to the form.
     */
    private function save(PageContext $page): Response
    {
        $form = WebhookList::fromForm($page->input('webhooks'), $page->input('titles'));
        foreach ($form['refused'] as $text) {
            $this->messages->addError(htmlspecialchars($this->translation->translate("%s doesn't seem to be a valid URL.", [mb_substr($text, 0, 200)]), ENT_QUOTES));
        }
        if (!$this->settings->isOverridden(self::SETTING)) {
            $this->settings->set(self::SETTING, $form['hooks']);
            $this->settings->save();
            if ($form['refused'] === []) {
                $this->messages->add($this->translation->translate('The webhooks were saved.'));
            }
        }

        return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/webhooks/');
    }
}
