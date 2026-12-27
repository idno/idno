<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Http;

use Idno\Config\SiteSettings;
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
 * One portfolio: `/profile/<handle>/portfolio/<slug or id>`. A draft (to anyone but its owner), a portfolio of another member, one of a member who is
 * banned with everything they posted, and one that does not exist all answer with the site's "not found" page.
 */
#[AsController]
final class ViewController
{
    /**
     * Builds the controller with what draws the page, finds members and portfolios, translates, and reads the site's settings.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Portfolios $portfolios,
        private readonly TemplateTranslation $translation,
        private readonly SiteSettings $settings,
    )
    {
    }

    /**
     * Draws one portfolio: its name, description and the posts the viewer may read, a page at a time.
     */
    #[Route('/{lead}profile/{handle}/portfolio/{key}{slash}', name: 'view', requirements: ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+', 'key' => '[^/.]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'IdnoPlugins\Portfolios\Pages\View')]
    public function __invoke(PageContext $page, string $handle, string $key): Response
    {
        $member = $this->members->byHandle($handle);
        $portfolio = $member === null ? null : $this->portfolios->findFor($member, rawurldecode($key));
        if ($member === null || $portfolio === null) {
            return $this->renderer->notFound($page);
        }
        $page->setOwner($member);
        // The page of the portfolio: the posts on it are drawn as items of a list
        $page->setPermalink(true, $portfolio);

        $portfolio->namePostsInJson();
        $visible = $portfolio->getVisibleItems();
        $perPage = max(1, (int) $this->settings->get('items_per_page', 10));
        $offset = max(0, (int) $page->input('offset'));

        $description = trim((string) preg_replace('/\s+/u', ' ', $portfolio->getDescriptionText()));
        if ($description === '') {
            $description = $this->translation->translate('A portfolio by %s', [strip_tags((string) $member->getTitle())]);
        }

        return $this->renderer->page($page, [
            'title' => (string) $portfolio->getTitle(),
            'description' => mb_strimwidth($description, 0, 300, '…', 'UTF-8'),
            'body' => $this->renderer->template('portfolios/view', [
                'portfolio' => $portfolio,
                'portfolio_owner' => $member,
                'items' => array_slice($visible, $offset, $perPage),
                'count' => count($visible),
                'offset' => $offset,
                'mine' => (string) $member->getID() === (string) $this->members->current()?->getID(),
                'can_edit' => $portfolio->canEdit(),
                'can_delete' => $portfolio->canDelete(),
            ]),
        ]);
    }
}
