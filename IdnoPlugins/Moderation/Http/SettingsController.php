<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Moderation\Service\Members;
use IdnoPlugins\Moderation\Service\Records;
use IdnoPlugins\Moderation\Service\Settings;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Moderation settings (`/admin/moderation/settings`): the address a member can write to about a decision, and whether administrators are emailed about
 * each new report. Administrators only; the form token is asked for by the page's lifecycle.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class SettingsController
{
    /**
     * Builds the controller from the services the settings page uses.
     *
     * @param PageRenderer $renderer draws the page and redirects
     * @param Members $members tells who is signed in
     * @param Records $records counts the open reports and the banned members shown on the page
     * @param Settings $settings the stored moderation settings
     * @param TemplateTranslation $translation the site's translation, for the page title and the messages
     * @param SessionMessages $messages the messages shown on the next page
     * @param SiteAddresses $addresses the site's addresses, for the page's own address and the redirect
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Records $records,
        private readonly Settings $settings,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Shows the moderation settings on a GET (the contact address and whether administrators are emailed about new reports), and saves them on a POST.
     */
    #[Route('/{lead}admin/moderation/settings{slash}', name: 'settings', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Moderation\Pages\Admin\Settings', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        $admin = $this->members->current();
        if ($admin === null || !$admin->isAdmin()) {
            return $this->renderer->denied($page);
        }

        if ($page->request()->isMethod('POST')) {
            $contact = trim($page->text('moderation_contact_email'));
            if ($this->settings->isFixed()) {
                $this->messages->addError(htmlspecialchars($this->translation->translate("These settings are fixed by the site's configuration."), ENT_QUOTES));
            } elseif ($contact !== '' && filter_var($contact, FILTER_VALIDATE_EMAIL) === false) {
                $this->messages->addError(htmlspecialchars($this->translation->translate("That doesn't look like an email address."), ENT_QUOTES));
            } else {
                $this->settings->save($contact, $page->text('moderation_notify_admins') !== '');
                $this->messages->add(htmlspecialchars($this->translation->translate('Your moderation settings were saved.'), ENT_QUOTES));
            }

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/moderation/settings');
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Moderation settings'),
            'body' => $this->renderer->templateOnACopy('moderation/admin/settings', [
                'tab' => 'settings',
                'url' => $this->addresses->displayUrl() . 'admin/moderation/settings',
                'contact' => $this->settings->storedContact(),
                'effective_contact' => $this->settings->contactEmail(),
                'notify' => $this->settings->notifiesAdmins(),
                'fixed' => $this->settings->isFixed(),
                'open_count' => $this->records->countOpen($admin),
                'banned_count' => $this->records->countBanned(),
            ]),
        ]);
    }
}
