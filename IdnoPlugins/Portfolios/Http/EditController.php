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
 * The form that makes a portfolio (`/portfolio/edit`) or changes one (`/portfolio/edit/<id>`): its name, its description, and whether it is a draft or
 * published. A POST with the status alone publishes or unpublishes. Only the portfolio's owner, signed in to a browser, with the form token.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class EditController
{
    /**
     * Keeps the services the portfolio form uses to find the portfolio, save it and answer.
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
     * Draws the form on a GET and saves it on a POST. Without an id it makes a new portfolio, up to the most a member may have.
     */
    #[Route('/{lead}portfolio/edit{slash}', name: 'new', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[Route('/{lead}portfolio/edit/{id}{slash}', name: 'edit', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Portfolios\Pages\Edit', methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page, string $id = ''): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }
        $new = $id === '';
        if ($new) {
            if (!$this->portfolios->mayMakeAnother($member)) {
                return $this->tooMany($page, $member);
            }
            $portfolio = new Portfolio();
            $portfolio->setOwner($member);
        } else {
            $portfolio = $this->portfolios->byId($id);
            if ($portfolio === null) {
                return $this->renderer->notFound($page);
            }
            if (!$portfolio->canEdit()) {
                return $this->renderer->denied($page);
            }
        }

        return $page->request()->isMethod('POST') ? $this->save($page, $portfolio, $new) : $this->form($page, $portfolio, $new);
    }

    /**
     * Sends the member back to their list of portfolios with a message that they already have the most they may.
     */
    private function tooMany(PageContext $page, \Idno\Entities\User $member): Response
    {
        $this->messages->addError(htmlspecialchars($this->translation->translate('You can have %d portfolios at most. Delete one to make another.', [Portfolio::MAX_PORTFOLIOS]), ENT_QUOTES));

        return $this->renderer->redirect($page, Portfolio::listURL($member));
    }

    /**
     * Draws the form for a new portfolio, or for the stored one with its name, description and whether it is published.
     */
    private function form(PageContext $page, Portfolio $portfolio, bool $new): Response
    {
        $title = $new ? $this->translation->translate('New portfolio') : $this->translation->translate('Edit portfolio');
        $owner = $portfolio->getOwner();

        return $this->renderer->page($page, [
            'title' => $title,
            'body' => $this->renderer->template('portfolios/edit', [
                'portfolio' => $portfolio,
                'heading' => $title,
                'new' => $new,
                // Not getTitle(): an entity with no title answers with a stand-in
                'name' => is_string($portfolio->title) ? $portfolio->title : '',
                'published' => !$new && $portfolio->getPublishStatus() !== 'draft',
                'action' => $new ? 'portfolio/edit' : 'portfolio/edit/' . $portfolio->getID(),
                'cancel' => $new ? ($owner ? Portfolio::listURL($owner) : $this->addresses->displayUrl()) : $portfolio->getURL(),
                'max_name' => Portfolio::MAX_NAME,
                'max_description' => Portfolio::MAX_DESCRIPTION,
            ]),
        ]);
    }

    /**
     * Saves the name, description and status the form posted, then goes on to the portfolio; goes back to the form with a message when the name is missing or the save fails.
     */
    private function save(PageContext $page, Portfolio $portfolio, bool $new): Response
    {
        $form = $new ? $this->addresses->displayUrl() . 'portfolio/edit' : $portfolio->getEditURL();
        $name = $page->input('name');
        $description = $page->input('description');
        $status = $page->text('publish_status');

        if ($name !== null || $new) {
            if (!is_string($name) || !$portfolio->setName($name)) {
                $this->messages->addError(htmlspecialchars($this->translation->translate('Give your portfolio a name.'), ENT_QUOTES));

                return $this->renderer->redirect($page, $form);
            }
        }
        if (is_string($description)) {
            $portfolio->setDescriptionText($description);
        }
        if ($status === 'published' || $status === 'draft') {
            $portfolio->setPublishStatus($status);
        } elseif ($new) {
            $portfolio->setPublishStatus('draft');
        }

        if (!$portfolio->save()) {
            $this->messages->addError(htmlspecialchars($this->translation->translate("We couldn't save your portfolio."), ENT_QUOTES));

            return $this->renderer->redirect($page, $form);
        }

        $text = match (true) {
            $new => $this->translation->translate('Your portfolio was created. Add posts to it from the menu on each of your posts.'),
            $name === null && $status === 'published' => $this->translation->translate('Your portfolio is published.'),
            $name === null && $status === 'draft' => $this->translation->translate('Your portfolio is a draft again. Only you can see it.'),
            default => $this->translation->translate('Your portfolio was saved.'),
        };
        $this->messages->add(htmlspecialchars($text, ENT_QUOTES));

        return $this->renderer->redirect($page, $portfolio->getURL());
    }
}
