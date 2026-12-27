<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Http;

use Idno\Core\Template;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use IdnoPlugins\IndiePub\Service\Micropub;
use IdnoPlugins\IndiePub\Service\MicropubError;
use IdnoPlugins\IndiePub\Service\MicropubRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The Micropub endpoint (`/micropub/endpoint`), for apps that post to the site for a member. A GET answers `q=config` and `q=syndicate-to`; a POST makes
 * a post (a form, a multipart form or a JSON document), adds a like, reply or RSVP to a post, deletes a post, or stores a file for the media endpoint.
 * It is open to a visitor of a private site: an app signs in first and carries its own credential (`Micropub::authenticate()`), and no request is
 * answered, whatever it asks, without one.
 */
#[AsController]
final class MicropubController
{
    /** Takes the Micropub service that does the work, the page renderer and the template that is told to answer as JSON. */
    public function __construct(
        private readonly Micropub $micropub,
        private readonly PageRenderer $renderer,
        private readonly Template $template,
    )
    {
    }

    /**
     * Answers a Micropub query (`q=config` or `q=syndicate-to`) for an app that holds a valid token. Without one the answer is 401.
     */
    #[Route('/{lead}micropub/endpoint{slash}', name: 'endpoint', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint', publicOnPrivateSite: true)]
    public function query(PageContext $page): Response
    {
        if (!$this->micropub->authenticate($page)) {
            return $this->refused($page, MicropubError::unauthorized());
        }

        $query = $page->requestField('q');
        $query = is_string($query) ? trim($query) : '';
        if ($query !== '') {
            // What the endpoint can do, and the member's syndication accounts, are for a client that was approved for Micropub: not for one approved only to sign in
            try {
                $this->micropub->requireScope(Micropub::MICROPUB_SCOPES);
            } catch (MicropubError $error) {
                return $this->refused($page, $error);
            }
        }
        if ($query === 'config') {
            return $this->answer($page, 200, (string) json_encode($this->micropub->config(), JSON_PRETTY_PRINT), 'application/json');
        }
        if ($query === 'syndicate-to') {
            return $this->answer($page, 200, $this->micropub->syndicateTo($page), Micropub::asksForJson($page->request()) ? 'application/json' : null);
        }

        // Nothing else is asked
        return $this->answer($page, 200, '', null);
    }

    #[Route('/{lead}micropub/endpoint{slash}', name: 'endpoint_post', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(
        name: 'IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint',
        publicOnPrivateSite: true,
        methods: ['POST'],
        formTokenReplacedBy: 'a member\'s IndieAuth access token (the `Authorization` header or the `access_token` field), the first administrator\'s API key, or a signed API request (the member\'s signature, made with their API key)',
    )]
    /**
     * Handles a Micropub POST: it makes, changes or deletes a post, or stores a file. Every answer is JSON, and a request without a valid token is refused with 401.
     */
    public function post(PageContext $page): Response
    {
        // Every answer, a refusal included, is JSON
        $this->template->setTemplateType('json');

        try {
            // A POST has no form token, so it carries its own credential: the session cookie of a signed-in browser is not enough
            if (!$this->micropub->authenticate($page)) {
                throw MicropubError::unauthorized();
            }

            $request = MicropubRequest::from($page);
            // A file with no action is for the media endpoint
            $media = empty($request->action) && $page->files('file') !== [];
            $action = $request->action ?? 'create';

            // A token does what the member approved it for, and is refused before anything is stored, fetched or announced to plugins. An action the endpoint
            // does not have still asks for its scope first.
            if ($media) {
                $this->micropub->requireScope(['media', 'create', 'post']);
            } elseif (is_string($action) && isset(Micropub::ACTION_SCOPES[$action])) {
                $this->micropub->requireScope(Micropub::ACTION_SCOPES[$action]);
            }

            $this->micropub->logArrival($page);
            $this->micropub->started($page);

            if ($media) {
                $url = $this->micropub->media($page);
                $json = Micropub::asksForJson($page->request());

                return $this->answer($page, 201, $json ? (string) json_encode(['url' => $url], JSON_PRETTY_PRINT) : $url, null, $url);
            }

            if ($action === 'create') {
                if ($request->annotation) {
                    $this->micropub->createAnnotation($request);

                    return $this->answer($page, 204, '', null);
                }

                return $this->answer($page, 201, '', null, $this->micropub->create($page, $request));
            }
            if ($action === 'delete') {
                $this->micropub->delete($page, $request);

                return $this->answer($page, 204, '', null);
            }

            // A JSON document names what it asks for, and an action the endpoint does not do (`update`, `undelete`) is refused, never read as a new post
            throw $request->json ? new MicropubError(400, 'invalid_request', 'Action not supported') : new MicropubError(501, 'not_implemented', 'Action not implemented');
        } catch (MicropubError $error) {
            return $this->refused($page, $error);
        }
    }

    /**
     * The answer to a request the endpoint refuses: a JSON error.
     */
    private function refused(PageContext $page, MicropubError $error): Response
    {
        $this->template->setTemplateType('json');
        $page->setStatus($error->status);

        $response = $this->renderer->page($page, $this->micropub->describe($error), $error->status);
        if ($error->scope !== null) {
            $response->headers->set('WWW-Authenticate', 'Bearer error="insufficient_scope", scope="' . $error->scope . '"');
        }

        return $response;
    }

    /** Makes a plain response with the given status, body, optional content type and optional `Location` header, marked not to be sniffed. */
    private function answer(PageContext $page, int $status, string $body, ?string $type, ?string $location = null): Response
    {
        $page->setStatus($status);
        $response = new Response($body, $status);
        if ($type !== null) {
            $response->headers->set('Content-Type', $type);
        }
        if ($location !== null) {
            $response->headers->set('Location', $location);
        }
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
