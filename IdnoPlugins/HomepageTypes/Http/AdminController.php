<?php

declare(strict_types=1);

namespace IdnoPlugins\HomepageTypes\Http;

use Idno\Common\ContentType;
use Idno\Config\SiteSettings;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SitePage;
use Idno\Http\Page\SiteAddresses;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\HomepageTypes\Main;
use IdnoPlugins\HomepageTypes\Service\HomepageChoice;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page for choosing which content types the home page lists: the form, and the save, which goes back to the form. The choice is
 * the stored setting `default_feed_content`, a list of category slugs; an empty list lists every type.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    private const SETTING = 'default_feed_content';

    /**
     * Takes what draws pages, the site settings that hold the choice, the translator, the session's messages and the site's addresses.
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
     * Shows the form of content types on a GET, and saves the choice on a POST and goes back to the form.
     */
    #[Route('/{lead}admin/homepage{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\HomepageTypes\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        return $page->request()->isMethod('POST') ? $this->save($page) : $this->form($page);
    }

    /**
     * Draws the form listing every registered content type, with the ones now chosen ticked (all of them when none is chosen).
     */
    private function form(PageContext $page): Response
    {
        $types = array_values(array_filter((array) ContentType::getRegistered(), static fn ($type) => $type instanceof ContentType));
        $chosen = Main::chosenClasses($this->settings->get(self::SETTING));
        $listed = $chosen !== [] ? $chosen : array_map(static fn (ContentType $type) => $type->getEntityClass(), $types);

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Homepage content'),
            // the form's variables go to the body's own draw, on a copy of the page's template: they are no variable of the page, which a JSON request prints
            'body' => $this->renderer->templateOnACopy('homepagetypes/admin', ['content_types' => $types, 'default_content_types' => $listed]),
        ]);
    }

    /**
     * Saves the chosen content types unless the setting is fixed by the site's configuration, says so on success, and redirects back to the form.
     */
    private function save(PageContext $page): Response
    {
        $kept = HomepageChoice::kept($page->input(self::SETTING), ContentType::getRegisteredCategorySlugs());
        if (!$this->settings->isOverridden(self::SETTING)) {
            $this->settings->set(self::SETTING, $kept);
            $this->settings->save();
            if ($this->settings->get(self::SETTING) === $kept) {
                $this->messages->add($this->translation->translate('The default homepage content types were saved.'));
            }
        }

        return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/homepage/');
    }
}
