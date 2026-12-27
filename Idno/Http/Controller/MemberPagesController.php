<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Member\MemberLists;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The page a signed-in member keeps for themselves: their drafts (`/drafts/`). It is for a signed-in member (a visitor is answered with the site's 403
 * page, after the page's events, as a legacy gatekeeper did) and read only, so the list is always the current member's.
 */
#[AsController]
final class MemberPagesController
{
    /** The number of drafts on a page. */
    public const DRAFTS_PER_PAGE = 25;

    /**
     * @param MemberLists $lists finds the member's own drafts
     * @param PageRenderer $renderer draws the page
     * @param TemplateTranslation $translation translates the page's text
     */
    public function __construct(
        private readonly MemberLists $lists,
        private readonly PageRenderer $renderer,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * The signed-in member's own drafts, newest first, 25 a page from the request's `offset` (an integer, whatever is written), with the total for the
     * paging links. A visitor gets the site's 403 page.
     */
    #[Route('/{lead}drafts{slash}', name: 'idno_drafts', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Drafts')]
    #[IsGranted('ROLE_USER')]
    public function drafts(PageContext $page): Response
    {
        $offset = (int) $page->input('offset', 0);
        $drafts = $this->lists->drafts(self::DRAFTS_PER_PAGE, $offset);

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Drafts'),
            'body' => $this->renderer->template('drafts', [
                'drafts' => $drafts['items'],
                'count' => self::DRAFTS_PER_PAGE,
                'offset' => $offset,
                'total' => $drafts['total'],
            ]),
        ]);
    }
}
