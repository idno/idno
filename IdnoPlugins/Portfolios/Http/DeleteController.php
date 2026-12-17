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
 * Deletes a portfolio: `POST /portfolio/delete/<id>` with the form token, by its owner. The posts in it are not touched. A GET only sends the member back.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class DeleteController
{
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
        if (!$portfolio->canEdit()) {
            return $this->renderer->denied($page);
        }
        $list = Portfolio::listURL($member);

        if ($portfolio->delete()) {
            $this->messages->add(htmlspecialchars($this->translation->translate('Your portfolio was deleted. The posts that were in it are still on your profile.'), ENT_QUOTES));
        } else {
            $this->messages->addError(htmlspecialchars($this->translation->translate("We couldn't delete your portfolio."), ENT_QUOTES));
        }

        return $this->renderer->redirect($page, $list);
    }
}
