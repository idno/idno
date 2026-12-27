<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Page;

/**
 * A page with no content of its own, set as the current page when an answer was not produced by any page: a 404, a refusal, or an
 * error page drawn in the site's shell. Constructing it is what makes it current (`Page::init()` does that). It reports itself as the
 * home page so that those answers carry the home page's body class.
 */
final class BarePage extends Page
{
    /**
     * The class name this page reports for itself: the home page's.
     */
    public function pageClassName(): string
    {
        return 'Idno\Pages\Homepage';
    }
}
