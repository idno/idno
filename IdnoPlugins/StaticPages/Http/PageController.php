<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Http;

use Idno\Core\UrlValidator;
use Idno\Http\Controller\Permalink\Permalinks;
use Idno\Http\Controller\Permalink\PostDeletion;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\StaticPages\Service\Categories;
use IdnoPlugins\StaticPages\Service\StoredPages;
use IdnoPlugins\StaticPages\StaticPage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A static page: its form (for a new page and a stored one), its delete, the page itself at `/pages/<slug>` and the list of pages at `/pages/`. The form, the delete and the save are
 * the administrator's; the page is anyone's who may read it, and answers as Markdown when it is asked for as Markdown. A form that cannot be saved (a
 * category the list does not have) is drawn again, at 400, with what was typed.
 */
#[AsController]
final class PageController
{
    /** The slug of a page's address: no dot, so that a `.md` after it is the request for the page as Markdown. */
    private const SLUG = '[^/.]+(?:\.md)?';

    /**
     * Takes the renderer and the services that find, check and delete pages, store session messages, translate text and list categories.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Permalinks $permalinks,
        private readonly PostDeletion $deletion,
        private readonly SessionMessages $messages,
        private readonly TemplateTranslation $translation,
        private readonly Categories $categories,
        private readonly StoredPages $pages,
    )
    {
    }

    /**
     * The form of a new page, and what a POST of it does: the page is saved and the administrator is sent to it.
     */
    #[Route('/{lead}staticpage/edit{slash}', name: 'create', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[Route('/{lead}staticpages/edit{slash}', name: 'create_plural', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function create(PageContext $page): Response
    {
        $new = new StaticPage();
        if (!$page->request()->isMethod('POST')) {
            return $this->form($page, $new);
        }

        return $this->store($page, $new);
    }

    /**
     * The form of a stored page, and what a POST of it does. A page that is not there is the site's missing page, for a POST as for the form (a POST
     * there once made a new page).
     */
    #[Route('/{lead}staticpage/edit/{id}{slash}', name: 'edit', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[Route('/{lead}staticpages/edit/{id}{slash}', name: 'edit_plural', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Edit', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function edit(PageContext $page, string $id): Response
    {
        $stored = $this->pages->find($id);
        if ($stored === null) {
            return $this->renderer->notFound($page);
        }
        if (!$this->permalinks->canEdit($stored)) {
            return $this->renderer->denied($page);
        }
        if (!$page->request()->isMethod('POST')) {
            return $this->form($page, $stored);
        }

        return $this->store($page, $stored);
    }

    /**
     * What a POST of a page's delete address does: only who may edit the page deletes it (`PostDeletion`: a page that is not there is answered as
     * one the member may not read is, sent home), the administrator is told, and goes back to where they came from unless that was the page itself.
     */
    #[Route('/{lead}staticpage/delete/{id}{slash}', name: 'delete', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[Route('/{lead}staticpages/delete/{id}{slash}', name: 'delete_plural', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Delete', methods: ['POST'])]
    public function delete(PageContext $page, string $id): Response
    {
        $stored = $this->pages->find($id);
        $refusal = $this->deletion->refusal($page, $stored);
        if ($refusal !== null) {
            return $refusal;
        }
        \assert($stored instanceof StaticPage);
        $own = [$stored->getURL(), $stored->getEditURL(), $stored->getDeleteURL()];
        if (!$this->permalinks->delete($stored)) {
            $this->messages->addError($this->translation->translate("We couldn't delete %s.", [htmlspecialchars($stored->getTitle(), ENT_QUOTES, 'UTF-8')]));
        }

        return $this->renderer->redirect($page, $this->afterDelete($page, $own));
    }

    /**
     * The list of the pages the viewer may read, under their categories in the administrator's order; pages of no category (or of one that is gone) come
     * last. With no page to show it is the site's missing page.
     */
    #[Route('/{lead}pages{slash}', name: 'index', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Index', methods: ['GET'])]
    public function index(PageContext $page): Response
    {
        $stored = $this->pages->byCategory();
        $groups = [];
        foreach ($this->categories->all() as $name) {
            if (!empty($stored[$name])) {
                $groups[] = ['name' => $name, 'pages' => $stored[$name]];
                unset($stored[$name]);
            }
        }
        $rest = array_merge(...array_values($stored));
        if ($rest !== []) {
            $groups[] = ['name' => '', 'pages' => $rest];
        }
        if ($groups === []) {
            return $this->renderer->notFound($page);
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Pages'),
            'body' => $this->renderer->template('staticpages/index', ['groups' => $groups]),
        ]);
    }

    /**
     * The page: for a request that asks for Markdown, the Markdown form. A page that is not there, is not a static page or that the viewer may not read
     * is the site's missing page (410: the address does not tell which pages exist). A page that forwards its visitors forwards them (the administrator sees
     * the page), but only to a web address.
     */
    #[Route('/{lead}pages/{slug}{slash}', name: 'view', requirements: ['lead' => '/?', 'slash' => '/?', 'slug' => self::SLUG], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\View', methods: ['GET'], markdownPermalink: true)]
    public function view(PageContext $page, string $slug): Response
    {
        $this->permalinks->selectMarkdownIfWanted($page);
        $stored = $this->readable($slug);
        if ($stored === null) {
            return $this->renderer->gone($page);
        }

        $forward = UrlValidator::httpUrl($stored->forward_url);
        if ($forward !== '' && !$this->permalinks->isAdministrator()) {
            return $this->renderer->redirect($page, $forward);
        }

        $page->setOwner($this->permalinks->owner($stored));
        // (a permalink with no entity of its own: a static page is not federated, so no ActivityPub alternate link is added to its head)
        $page->setPermalink();
        $updated = $this->permalinks->updated($stored);
        if ($updated > 0) {
            $page->setLastModified($updated);
        }
        if ($this->permalinks->wantsMarkdown($page)) {
            return $this->permalinks->markdown($page, $stored);
        }

        return $this->renderer->page($page, [
            'title' => $stored->getTitle(),
            'body' => $this->renderer->template('staticpages/page', ['object' => $stored]),
            'description' => $stored->getShortDescription(),
        ]);
    }

    /**
     * What a POST to a page's own address does: the administrator who may edit the page saves what the request holds into it and is sent to it. A visitor
     * and a member who may not edit it are refused; one that may not read it is answered as the missing page is (sent home).
     */
    #[Route('/{lead}pages/{slug}{slash}', name: 'save', requirements: ['lead' => '/?', 'slash' => '/?', 'slug' => '[^/.]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\View', methods: ['POST'])]
    public function save(PageContext $page, string $slug): Response
    {
        if (!$this->permalinks->isLoggedIn()) {
            return $this->renderer->denied($page);
        }
        $stored = $this->readable($slug);
        if ($stored === null) {
            // answered as core answers a post that is not there or that may not be read: sent home (a signed request is given the forward as JSON)
            return $this->renderer->redirect($page);
        }
        if (!$this->permalinks->canEdit($stored)) {
            return $this->renderer->denied($page);
        }

        return $this->store($page, $stored);
    }

    /**
     * Saves what the form holds into the page and sends the administrator to it; a form that cannot be saved is drawn again, at 400, with what was typed.
     */
    private function store(PageContext $page, StaticPage $stored): Response
    {
        if (!$this->permalinks->saveFromInput($stored)) {
            return $this->form($page, $stored, 400);
        }

        return $this->renderer->redirect($page, $stored->getURL());
    }

    /**
     * Draws the page's form, with the categories and the selected one, at the given status.
     */
    private function form(PageContext $page, StaticPage $stored, int $status = 200): Response
    {
        $page->setOwner($this->permalinks->owner($stored));
        // Without the spaces an older version stored a renamed category with, so that the list's option for it is the one selected
        $category = !empty($stored->category) ? trim((string) $stored->category) : $page->text('category');
        $form = $this->renderer->template('entity/StaticPage/edit', [
            'categories' => $this->categories->all(),
            'category' => $category,
            'object' => $stored,
        ]);

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Edit page'),
            'body' => $this->renderer->template('entity/editwrapper', ['body' => $form]),
        ], $status);
    }

    /**
     * The static page an address names (by id, else by slug) that the viewer may read; null for anything else.
     */
    private function readable(string $slug): ?StaticPage
    {
        if (in_array($slug, ['', '0'], true)) {
            return null;
        }
        $found = $this->permalinks->find($slug);

        return $found instanceof StaticPage && $this->permalinks->canRead($found) ? $found : null;
    }

    /**
     * Where the administrator goes after a delete: back to the page they came from (on this site), unless that was the page itself, which is gone;
     * else the home page.
     *
     * @param list<string> $own the page's own addresses
     */
    private function afterDelete(PageContext $page, array $own): string
    {
        $referrer = (string) $page->request()->headers->get('Referer', '');
        $path = rtrim((string) parse_url($referrer, PHP_URL_PATH), '/');
        foreach ($own as $address) {
            $mine = rtrim((string) parse_url($address, PHP_URL_PATH), '/');
            if ($mine !== '' && ($path === $mine || str_starts_with($path, $mine . '/'))) {
                return '';
            }
        }

        return $referrer === '' ? '' : $this->permalinks->referrer($page);
    }
}
