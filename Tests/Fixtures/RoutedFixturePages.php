<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test-environment only: the page routed by the table (`RoutedFixtureController`): a page that lists the arguments the action received and whether the
 * Markdown form was asked.
 */
final class RoutedFixturePages
{
    /**
     * Keeps the renderer that draws the page.
     */
    public function __construct(private readonly PageRenderer $renderer)
    {
    }

    /**
     * Draws a page that prints the arguments the routed action received and whether the Markdown form was asked for.
     */
    public function draw(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => 'A routed page',
            'description' => 'A page routed by the legacy table.',
            'body' => '<p>arguments=' . htmlspecialchars(json_encode($page->arguments(), JSON_THROW_ON_ERROR), ENT_QUOTES) . ' markdown=' . ($page->markdownSuffixRequested() ? 'yes' : 'no') . '</p>',
        ]);
    }
}
