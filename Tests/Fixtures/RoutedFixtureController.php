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
    public function __construct(private readonly RoutedFixturePages $pages)
    {
    }

    #[SitePage(name: 'Tests\Fixtures\RoutedPlaceholder')]
    #[RoutedByLegacyTable(route: 'idno_test_routed')]
    public function show(PageContext $page): Response
    {
        return $this->pages->draw($page);
    }
}
