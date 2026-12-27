<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Portfolios\Portfolio;
use IdnoPlugins\Portfolios\Service\Members;
use IdnoPlugins\Portfolios\Service\Portfolios;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Changes the posts of one portfolio: `POST /portfolio/items/<id>` with the form token, "remove", "up", "down" or "add" for the post named in `object` (its
 * record id). Only the portfolio's owner, and only with their own posts.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class ItemsController
{
    /**
     * @param PageRenderer $renderer Draws the redirect and the error pages
     * @param Members $members Looks up the signed-in member
     * @param Portfolios $portfolios Finds portfolios and the posts that may go in them
     * @param TemplateTranslation $translation Translates the messages
     * @param SessionMessages $messages Holds the message shown on the next page
     * @param SiteAddresses $addresses The site's addresses
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Portfolios $portfolios,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Removes a post from the portfolio, moves it up or down, or adds it, as the POST asks. Only the portfolio's owner may, and only with their own posts.
     */
    #[Route('/{lead}portfolio/items/{id}{slash}', name: 'items', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Portfolios\Pages\Items', methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page, string $id): Response
    {
        if ($this->members->current() === null) {
            return $this->renderer->denied($page);
        }
        if (!$page->request()->isMethod('POST')) {
            return $this->renderer->redirect($page, $this->addresses->displayUrl());
        }
        $portfolio = $this->portfolios->byId($id);
        if ($portfolio === null) {
            return $this->renderer->notFound($page);
        }
        if (!$portfolio->canEdit()) {
            return $this->renderer->denied($page);
        }

        $object = $page->text('object');
        $action = $page->text('action');
        $changed = false;
        if ($object !== '') {
            $changed = match ($action) {
                'remove' => $portfolio->removeItem($object),
                'up' => $portfolio->moveItemPastVisible($object, -1),
                'down' => $portfolio->moveItemPastVisible($object, 1),
                'add' => $this->add($portfolio, $object),
                default => false,
            };
        }

        if ($changed && $portfolio->save()) {
            if ($action === 'remove') {
                $this->messages->add(htmlspecialchars($this->translation->translate('The post was taken out of this portfolio.'), ENT_QUOTES));
            }
        } elseif ($action === 'add') {
            $full = count($portfolio->getItemIds()) >= Portfolio::MAX_ITEMS;
            $text = $full
                ? $this->translation->translate('A portfolio holds %d posts at most.', [Portfolio::MAX_ITEMS])
                : $this->translation->translate("That post can't go into this portfolio.");
            $this->messages->addError(htmlspecialchars($text, ENT_QUOTES));
        }

        return $this->renderer->redirect($page, $portfolio->getURL());
    }

    /**
     * Adds a post to a portfolio, when the post is one the signed-in member may edit.
     *
     * @param Portfolio $portfolio The portfolio to add to
     * @param string $id The post's record id
     *
     * @return bool True when the post was added; false when it does not exist, the member may not edit it, or the portfolio would not take it
     */
    private function add(Portfolio $portfolio, string $id): bool
    {
        $post = $this->portfolios->post($id);

        return $post !== null && $post->canEdit() && $portfolio->addItem($post);
    }
}
