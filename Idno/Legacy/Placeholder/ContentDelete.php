<?php

declare(strict_types=1);

namespace Idno\Legacy\Placeholder;

/**
 * What the legacy route table holds for the delete address of a content type that registers its addresses with `PageHandler::addContentEditRoute()` and `addContentDeleteRoute()`: the pattern stays a
 * pattern of the legacy table (registered where the content type's plugin registers its pages), and `Idno\Legacy\LegacyRoutedPages` serves a request the router
 * would have given to this class with the action it names. It serves nothing of its own: a method the action does not take is the site's 404 page.
 */
final class ContentDelete
{
    /**
     * @var array{0: class-string, 1: string}|null
     */
    public const ACTION = [\Idno\Http\Controller\ContentController::class, 'delete'];
}
