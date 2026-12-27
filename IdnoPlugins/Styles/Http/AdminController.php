<?php

declare(strict_types=1);

namespace IdnoPlugins\Styles\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Styles\Service\Stylesheet;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page for the site's own CSS: the editor, and the save (typed text, or an uploaded file that replaces it), which goes back to
 * the editor.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    /** Takes the page renderer, the site's stylesheet, the translation, the site's addresses and the session messages. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Stylesheet $stylesheet,
        private readonly TemplateTranslation $translation,
        private readonly SiteAddresses $addresses,
        private readonly SessionMessages $messages,
    )
    {
    }

    /**
     * Shows the CSS editor on a GET, and saves the CSS on a POST.
     */
    #[Route('/{lead}admin/styles{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Styles\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        return $page->request()->isMethod('POST') ? $this->save($page) : $this->form($page);
    }

    /** Draws the CSS editor with the stylesheet as it is now. */
    private function form(PageContext $page): Response
    {
        $css = $this->stylesheet->css();

        // The CSS is no secret: it stays a variable of the page, as it was (the JSON of the page has it)
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Site styles'),
            'css' => $css,
            'body' => $this->renderer->templateOnACopy('styles/admin', ['css' => $css]),
        ]);
    }

    /** Stores the CSS that was typed, or the uploaded file's text when a file was received, after cleaning it, then goes back to the editor. */
    private function save(PageContext $page): Response
    {
        $css = $page->text('css');
        $import = $page->file('import');
        if ($import->received()) {
            $css = (string) @file_get_contents($import->path);
        }
        $this->stylesheet->save(Stylesheet::clean($css));
        $this->messages->add($this->translation->translate('The styles were saved.'));

        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/styles/');
    }
}
