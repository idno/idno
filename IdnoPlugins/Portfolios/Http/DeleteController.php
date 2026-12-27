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
 * Deletes a portfolio: `POST /portfolio/delete/<id>` with the form token, by its owner or an administrator. The posts in it are not touched. A GET only sends the member back.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class DeleteController
{
    /**
     * Takes the renderer and the services that find members and portfolios, translate text, store session messages and give the site's addresses.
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
     * Deletes the portfolio on a POST, if the member is its owner or an administrator. A GET only sends the member back.
     */
    #[Route('/{lead}portfolio/delete/{id}{slash}', name: 'delete', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Portfolios\Pages\Delete', methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page, string $id): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }
        if (!$page->request()->isMethod('POST')) {
            // Deleting is done with a POST from the portfolio's page
            return $this->renderer->redirect($page, $this->addresses->displayUrl());
        }
        $portfolio = $this->portfolios->byId($id);
        if ($portfolio === null) {
            return $this->renderer->notFound($page);
        }
        if (!$portfolio->canDelete()) {
            return $this->renderer->denied($page);
        }
        $own = $portfolio->canEdit();
        $owner = $portfolio->getOwner();
        $list = $own || !($owner instanceof \Idno\Entities\User) ? Portfolio::listURL($member) : Portfolio::listURL($owner);

        if ($portfolio->delete()) {
            $text = $own
                ? $this->translation->translate('Your portfolio was deleted. The posts that were in it are still on your profile.')
                : $this->translation->translate("The portfolio was deleted. The posts that were in it are still on their owner's profile.");
            $this->messages->add(htmlspecialchars($text, ENT_QUOTES));
        } else {
            $this->messages->addError(htmlspecialchars($this->translation->translate("We couldn't delete the portfolio."), ENT_QUOTES));
        }

        return $this->renderer->redirect($page, $list);
    }
}
