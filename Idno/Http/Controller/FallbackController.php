<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Page\SitePage;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The lowest-priority route: an address no other route takes, for any path and any method. A page whose address the site decides at run time (a post's
 * permalink, a profile, a content type's form) is found in the route table first (`Idno\Legacy\LegacyRoutedPages` routes the request to its action); what
 * is left is the site's own 404 page, drawn as every error of a site page is (`PageExceptionListener`), for every method.
 *
 * The page's name is the one the site's 404 page has always carried, so its body class (`idno_pages_homepage`) is what themes and recorded answers know.
 */
#[AsController]
final class FallbackController
{
    /** The route's name, which the routing by the table and the plugin route gate look for. */
    public const ROUTE = 'idno_fallback';

    /**
     * Answers the 404 page. The route has `utf8: false`, unlike every other route (config/packages/framework.php): a path that is not valid UTF-8 is an
     * address too.
     */
    #[Route('/{path}', name: self::ROUTE, requirements: ['path' => '.*'], priority: -1000, utf8: false)]
    #[SitePage(name: 'Idno\Pages\Homepage', publicOnPrivateSite: true, notFound: true)]
    public function __invoke(): never
    {
        throw new NotFoundHttpException();
    }
}
