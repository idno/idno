<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\RoutedByLegacyTable;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Test-environment only: an action routed by the route table, with no `#[Route]`: `show` for the placeholder `RoutedPlaceholder`. It makes one call of
 * `RoutedFixturePages`.
 */
#[AsController]
final class RoutedFixtureController
{
    /**
     * Takes the test service that draws the page.
     *
     * @param RoutedFixturePages $pages The service the action calls.
     */
    public function __construct(private readonly RoutedFixturePages $pages)
    {
    }

    /**
     * Draws the fixture page for the request, as the placeholder the route table chose.
     *
     * @param PageContext $page The request's page context.
     * @return Response The drawn page.
     */
    #[SitePage(name: 'Tests\Fixtures\RoutedPlaceholder')]
    #[RoutedByLegacyTable(route: 'idno_test_routed')]
    public function show(PageContext $page): Response
    {
        return $this->pages->draw($page);
    }
}
