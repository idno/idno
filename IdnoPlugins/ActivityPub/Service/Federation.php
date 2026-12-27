<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Service;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use IdnoPlugins\ActivityPub\Main;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whether this site federates, what the federation addresses answer when it does not (or when they are asked in a way they do not take), and how they
 * answer when they do.
 *
 * A private site (the `walled_garden` setting) does not federate: nothing its members post may leave it, and it does not say who they are. Then there
 * are no actors, outboxes, collections, inboxes or NodeInfo. This is asked on every request, so making the site private or public again takes effect
 * at once.
 */
final class Federation
{
    /**
     * Takes the renderer that answers a request the site does not federate.
     */
    public function __construct(private readonly PageRenderer $renderer)
    {
    }

    /**
     * Whether this site federates. A private site does not.
     */
    public function federates(): bool
    {
        return Main::federates();
    }

    /**
     * What an address of the federation answers before it reads anything, or null when it goes on. Not federating is a 404 with the JSON
     * `{"error":"Not found"}` (empty for a HEAD), to any method, whoever asks and for a member that exists and one that does not alike: not 403 or
     * 401, which other servers ask again after with a signature, and not 410, which tells them to forget the member for good (the site may be made
     * public again). On a site that does federate, a method the address does not take (only GET and HEAD, unless it says otherwise: an inbox
     * takes POST) is the site's own 404 page.
     *
     * @param list<string> $takes the methods the address answers, upper case
     */
    public function refusal(PageContext $page, array $takes = ['GET', 'HEAD']): ?Response
    {
        $method = $page->request()->getRealMethod();
        if (!$this->federates()) {
            return $this->answer($page, 404, $method === 'HEAD' ? '' : (string) json_encode(['error' => 'Not found']), 'application/json');
        }

        return in_array($method, $takes, true) ? null : $this->renderer->notFound($page);
    }

    /**
     * A JSON document as the federation sends it: pretty-printed with the slashes left as they are, in the type given (`application/activity+json`
     * for an ActivityStreams document).
     *
     * @param PageContext          $page     The request being answered
     * @param array<string, mixed> $document The document to send, which is encoded as JSON
     * @param string               $type     The `Content-Type` of the answer
     * @param int                  $status   The status code of the answer
     */
    public function document(PageContext $page, array $document, string $type = 'application/activity+json', int $status = 200): Response
    {
        return $this->answer($page, $status, (string) json_encode($document, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), $type);
    }

    /**
     * An answer as the federation sends it: the body as given, in the type given, with `nosniff`.
     */
    public function answer(PageContext $page, int $status, string $body, string $type): Response
    {
        $page->setStatus($status);
        $response = new Response($body, $status, ['Content-Type' => $type]);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
