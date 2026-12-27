<?php

declare(strict_types=1);

namespace IdnoPlugins\Styles\Http;

use Idno\Http\Page\HttpDate;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use IdnoPlugins\Styles\Service\Stylesheet;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `/styles/site/`: the site's own CSS, for every visitor (a private site's too, so its sign-in page is styled). It is CSS and nothing else: the type is
 * `text/css`, `nosniff` keeps a browser from reading it as anything but, and it is offered as a download. A browser may keep it for five minutes and
 * asks again with the ETag, which is the version of the CSS; the link in a page's head carries the same version, so a changed stylesheet is a new
 * address.
 */
#[AsController]
final class StylesheetController
{
    private const KEEP_SECONDS = 300;

    /** Takes the site's stylesheet. */
    public function __construct(private readonly Stylesheet $stylesheet)
    {
    }

    /**
     * Serves the site's CSS as a stylesheet, with an ETag made from its content and a cache lifetime, so browsers fetch it again only when it changes.
     */
    #[Route('/{lead}styles/site{slash}', name: 'site', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Styles\Pages\Styles\Site', publicOnPrivateSite: true)]
    public function __invoke(PageContext $page): Response
    {
        $css = $this->stylesheet->css();

        $response = new Response($css, $page->status());
        $response->headers->set('Content-Type', 'text/css; charset=UTF-8');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Disposition', 'attachment; filename=style.site.css');
        $response->setEtag(Stylesheet::versionOf($css));
        // The three lines are the page's own: without them the session's `no-cache` lines would stay beside `max-age`
        $page->setCaching([
            'Cache-Control' => 'public, max-age=' . self::KEEP_SECONDS,
            'Pragma' => 'public',
            'Expires' => HttpDate::format(time() + self::KEEP_SECONDS),
        ]);
        $response->isNotModified($page->request());

        return $response;
    }
}
