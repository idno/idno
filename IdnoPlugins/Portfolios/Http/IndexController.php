<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Portfolios\Service\Members;
use IdnoPlugins\Portfolios\Service\Portfolios;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A member's portfolios: `/profile/<handle>/portfolios`. The member sees all of them, anyone else the published ones. A member who is banned together
 * with everything they posted has no portfolios to show, as they have no profile.
 */
#[AsController]
final class IndexController
{
    /**
     * @param PageRenderer $renderer draws the page
     * @param Members $members finds the member by handle and the signed-in member
     * @param Portfolios $portfolios finds the member's portfolios
     * @param TemplateTranslation $translation translates the page's text
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Portfolios $portfolios,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * Draws a member's list of portfolios: all of them for the member and for administrators, the published ones for anyone else.
     */
    #[Route('/{lead}profile/{handle}/portfolios{slash}', name: 'index', requirements: ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'IdnoPlugins\Portfolios\Pages\Index')]
    public function __invoke(PageContext $page, string $handle): Response
    {
        $member = $this->members->byHandle($handle);
        if ($member === null) {
            return $this->renderer->notFound($page);
        }
        $page->setOwner($member);

        $mine = (string) $member->getID() === (string) $this->members->current()?->getID();
        $name = strip_tags((string) $member->getTitle());
        $title = $mine ? $this->translation->translate('Your portfolios') : $this->translation->translate("%s's portfolios", [$name]);

        return $this->renderer->page($page, [
            'title' => $title,
            'description' => $this->translation->translate('Portfolios by %s', [$name]),
            'body' => $this->renderer->template('portfolios/list', [
                'portfolio_owner' => $member,
                'portfolios' => $this->portfolios->forOwner($member),
                'heading' => $title,
                'mine' => $mine,
            ]),
        ]);
    }
}
