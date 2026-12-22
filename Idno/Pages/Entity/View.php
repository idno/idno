<?php

declare(strict_types=1);

namespace Idno\Pages\Entity;

/**
 * The name a content type registers its permalink pattern under: `routes()->addRoute('/entry/:id/.*', \Idno\Pages\Entity\View::class)` (core registers
 * `/view/:id` and the post's address the same way). It is no page: it names the action that serves the address (`ACTION`, which
 * `Idno\Legacy\LegacyRoutedPages` routes the request to), and says the address has a Markdown form (`MarkdownPermalink`).
 *
 * Not final, so that a 1.x plugin's class that extends it still loads; such a subclass names no action and serves nothing.
 */
class View implements \Idno\Common\MarkdownPermalink
{
    /** The action that serves a post's permalink */
    public const ACTION = [\Idno\Http\Controller\PermalinkController::class, 'view'];
}
