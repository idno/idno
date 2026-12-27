<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Discovery\Webfinger;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * WebFinger, at `/.well-known/webfinger`: how another server finds a member's profile and actor from `acct:<handle>@<host>`. It is open to a visitor of a
 * private site, so that other servers get the same 404 for every resource and never a 403 that says the site is private.
 */
#[AsController]
final class WebfingerController
{
    /**
     * Keeps the service that answers WebFinger lookups.
     */
    public function __construct(private readonly Webfinger $webfinger)
    {
    }

    /**
     * Answers a WebFinger lookup (`?resource=acct:<handle>@<host>`) with the member's descriptor as JSON, or the site's 404 page when the resource names nobody.
     */
    #[Route('/{lead}.well-known/webfinger{slash}', name: 'idno_webfinger', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Webfinger\View', publicOnPrivateSite: true)]
    public function __invoke(PageContext $page): Response
    {
        return $this->webfinger->answer($page);
    }
}
