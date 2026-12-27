<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Discovery\MentionCandidates;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `/search/mentions.json`: the member list behind the editor's @-mention picker, the members' handles, names and avatars as JSON. It is open to whoever
 * may see the site (the walled garden refuses a visitor of a private site, as for every page that is not public) and gives nothing but those three values.
 */
#[AsController]
final class MentionSearchController
{
    /**
     * Builds the endpoint with the source of mention candidates.
     */
    public function __construct(private readonly MentionCandidates $candidates)
    {
    }

    /**
     * Answers the editor's @-mention picker with the members it may offer, as JSON: handle, name and avatar for each. The `username` field is the name typed so far, which plugins can use to add candidates. Nothing else of a member is given.
     */
    #[Route('/{lead}search/mentions.json{slash}', name: 'idno_mention_search', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Search\Mentions')]
    public function __invoke(PageContext $page): Response
    {
        $username = $page->input('username');

        return new Response(
            (string) json_encode($this->candidates->candidates(is_string($username) ? $username : '')),
            200,
            ['Content-Type' => 'application/json']
        );
    }
}
