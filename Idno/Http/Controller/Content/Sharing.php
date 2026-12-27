<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Content;

/**
 * What the share page asks the site: facts and calls only; which input wins, how the shared address is cleaned and what the form is given are `ContentPages`'.
 */
interface Sharing
{
    /**
     * The short form of an address, as the `url/shorten` listeners make it (the address itself when none does).
     */
    public function shortUrl(string $url): string;

    /**
     * What kind of post the page at an address calls for: `reply` when it holds an `h-entry`, `rsvp` when it holds an `h-event` (the last of them wins),
     * else `note`. The page is fetched through the remote client (an address that is no public http or https address is never fetched); a page that cannot be
     * fetched or read is a `note`, never an error.
     */
    public function postTypeOf(string $url): string;

    /**
     * The other addresses the page at an address says it was also published at (`rel=syndication`, `u-syndication`), through the same fetch.
     *
     * @return list<string> the other addresses the page names (an empty list when it names none or cannot be fetched)
     */
    public function replyTargetsOf(string $url): array;

    /**
     * The edit address of the content type registered for a kind of post (`note`, `reply`, `rsvp`, `bookmark`, ...), or null when none is.
     */
    public function editUrlFor(string $postType): ?string;

    /**
     * The Twitter accounts the signed-in member has connected, without the `@`.
     *
     * @return list<string> the handles of the connected accounts (an empty list when nobody is signed in or none is connected)
     */
    public function twitterHandlesOfMember(): array;
}
