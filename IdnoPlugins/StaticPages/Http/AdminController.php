<?php

declare(strict_types=1);

namespace IdnoPlugins\StaticPages\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\StaticPages\Service\Categories;
use IdnoPlugins\StaticPages\Service\Homepage;
use IdnoPlugins\StaticPages\Service\StoredPages;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page for the static pages: the pages and the categories, and what it does to them. Adding, renaming and deleting a category, and
 * choosing or clearing the home page, are forms that post and go back to the page (a GET of any of them goes back to the page too, and changes
 * nothing). Dragging a category or a page to a new place posts from the page's script and is answered with a status and no body: 202 when it was done,
 * 400 for a position or a category that is not there, 404 for a page that is not there.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    /** Takes the page renderer, the translation, the site's addresses, the categories, the stored pages and the home page setting. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly TemplateTranslation $translation,
        private readonly SiteAddresses $addresses,
        private readonly Categories $categories,
        private readonly StoredPages $pages,
        private readonly Homepage $homepage,
    )
    {
    }

    /**
     * The administration page: the categories, each with its pages, and the page that is the home page.
     */
    #[Route('/{lead}admin/staticpages{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Admin', settingsPage: true)]
    public function index(PageContext $page): Response
    {
        $categories = $this->categories->all();
        $pages = [];
        $counts = [];
        $byCategory = $this->pages->byCategory();
        foreach (array_merge([Categories::NONE], $categories) as $category) {
            $pages[$category] = $byCategory[$category] ?? [];
            $counts[$category] = count($pages[$category]);
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Pages'),
            'categories' => $categories,
            'pages' => $pages,
            // The number of pages in each category is for the body's own draw: it is no variable of the page
            'body' => $this->renderer->templateOnACopy('staticpages/admin', ['categories' => $categories, 'pages' => $pages, 'category_counts' => $counts]),
        ]);
    }

    /**
     * Adds a category on a POST, then goes back to the administration page.
     */
    #[Route('/{lead}admin/staticpages/add{slash}', name: 'add_category', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Admin\AddCategory', settingsPage: true, methods: ['GET', 'POST'])]
    public function addCategory(PageContext $page): Response
    {
        if ($page->request()->isMethod('POST')) {
            $this->categories->add($page->text('category'));
        }

        return $this->backToTheAdministration($page);
    }

    /**
     * Renames a category on a POST, then goes back to the administration page.
     */
    #[Route('/{lead}admin/staticpages/edit{slash}', name: 'edit_category', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Admin\EditCategory', settingsPage: true, methods: ['GET', 'POST'])]
    public function editCategory(PageContext $page): Response
    {
        if ($page->request()->isMethod('POST')) {
            $this->categories->rename($page->text('category'), $page->text('new_category'));
        }

        return $this->backToTheAdministration($page);
    }

    /**
     * Removes a category on a POST, then goes back to the administration page.
     */
    #[Route('/{lead}admin/staticpages/delete{slash}', name: 'delete_category', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Admin\DeleteCategory', settingsPage: true, methods: ['GET', 'POST'])]
    public function deleteCategory(PageContext $page): Response
    {
        if ($page->request()->isMethod('POST')) {
            $this->categories->remove($page->text('category'));
        }

        return $this->backToTheAdministration($page);
    }

    /**
     * Moves a category to a new position. It answers 202 when it moved and 400 when it could not.
     */
    #[Route('/{lead}admin/staticpages/reorder{slash}', name: 'reorder_categories', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Admin\ReorderCategory', settingsPage: true, methods: ['POST'])]
    public function reorderCategories(PageContext $page): Response
    {
        $done = $this->categories->move($page->text('category'), (int) $page->text('position'));

        return new Response('', $done ? 202 : 400);
    }

    /**
     * Moves a page to a new position in its category. It answers 202 when it moved, 400 when it could not, and 404 for a page that does not exist.
     */
    #[Route('/{lead}admin/staticpages/reorder/page{slash}', name: 'reorder_pages', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\Admin\ReorderPage', settingsPage: true, methods: ['POST'])]
    public function reorderPages(PageContext $page): Response
    {
        $dragged = $this->pages->find($page->input('page'));
        if ($dragged === null) {
            return new Response('', 404);
        }

        return new Response('', $this->pages->reorder($dragged, (int) $page->text('position')) ? 202 : 400);
    }

    /**
     * Makes a page the home page on a POST, then goes back to the administration page with a code in `test` that says what happened (0 nothing asked, 1 no such page, 2 done).
     */
    #[Route('/{lead}staticpage/homepage/set/{id}{slash}', name: 'set_homepage', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[Route('/{lead}staticpages/homepage/set/{id}{slash}', name: 'set_homepage_plural', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\SetHomepage', methods: ['GET', 'POST'])]
    public function setHomepage(PageContext $page, string $id): Response
    {
        // Where the administrator is sent back to carries what happened, as it always has: 0 nothing was asked, 1 there is no such page, 2 asked
        if (!$page->request()->isMethod('POST')) {
            return $this->backToTheAdministration($page, '?test=0');
        }
        if ($this->pages->find($id) === null) {
            return $this->backToTheAdministration($page, '?test=1');
        }
        $this->homepage->set($id);

        return $this->backToTheAdministration($page, '?test=2');
    }

    /**
     * Stops a page being the home page on a POST. Only the page that is the home page can be cleared.
     */
    #[Route('/{lead}staticpage/homepage/clear/{id}{slash}', name: 'clear_homepage', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[Route('/{lead}staticpages/homepage/clear/{id}{slash}', name: 'clear_homepage_plural', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\StaticPages\Pages\ClearHomepage', methods: ['GET', 'POST'])]
    public function clearHomepage(PageContext $page, string $id): Response
    {
        // Only the page that is the home page can be cleared: another page's address changes nothing
        if ($page->request()->isMethod('POST') && $this->pages->find($id) !== null && $this->homepage->currentId() === $id) {
            $this->homepage->clear();
        }

        return $this->backToTheAdministration($page);
    }

    /** Redirects to the administration page, with the query string added when there is one. */
    private function backToTheAdministration(PageContext $page, string $query = ''): Response
    {
        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/staticpages/' . $query);
    }
}
