<?php

declare(strict_types=1);

namespace Idno\Common;

/**
 * Marks a class registered in the route table as the permalink of an entity, which answers with the entity's Markdown form too
 * (`Idno\Pages\Entity\View`): a GET of `<address>.md` that nothing else answers is routed as a request for `<address>` in Markdown
 * (`PageHandler::routedFor()`).
 */
interface MarkdownPermalink
{
    // A marker with nothing to implement: a page opts in by declaring it.
}
