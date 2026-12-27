<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Http;

use Idno\Http\Page\HttpDate;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use IdnoPlugins\Atmosphere\Service\ClientMetadata;
use IdnoPlugins\Atmosphere\Service\Publication;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The two addresses other servers read, with no one signed in: the OAuth client metadata (a member's own server fetches it to learn whom it is asked
 * to approve) and the site's publication (`/.well-known/site.standard.publication`, the `at://` address that ties the domain to the publication
 * record on a PDS). Both only read; any other method is the site's 404. The publication is not named on a private site, which tells no other
 * server who its members are.
 */
#[AsController]
final class PublicController
{
    private const KEEP_SECONDS = 3600;

    /**
     * Builds the controller with the source of the client metadata document and the site's publication record.
     */
    public function __construct(
        private readonly ClientMetadata $metadata,
        private readonly Publication $publication,
    )
    {
    }

    /**
     * The OAuth client metadata document the member's own server reads to know which application is asking to connect.
     */
    #[Route('/{lead}atmosphere/client-metadata.json{slash}', name: 'client_metadata', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\ClientMetadata', publicOnPrivateSite: true)]
    public function clientMetadata(PageContext $page): Response
    {
        return $this->answer($page, 200, (string) json_encode($this->metadata->document(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 'application/json');
    }

    /**
     * The `at://` address of the site's publication record, as plain text, for `.well-known/site.standard.publication`. It is a 404 when the site has none.
     */
    #[Route('/{lead}.well-known/site.standard.publication{slash}', name: 'publication', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Atmosphere\Pages\WellKnownPublication', publicOnPrivateSite: true)]
    public function publication(PageContext $page): Response
    {
        $address = $this->publication->address();
        if ($address === null) {
            $page->setStatus(404);

            return $this->answer($page, 404, 'No AT Protocol publication configured.', 'text/plain');
        }

        return $this->answer($page, 200, $address, 'text/plain');
    }

    /**
     * A plain answer for another server to read: the body with its type, `nosniff`, and for a 200 a public cache lifetime of an hour.
     *
     * @param PageContext $page   The request's page, which is given the caching lines of a 200
     * @param int         $status The HTTP status
     * @param string      $body   The text of the answer
     * @param string      $type   The Content-Type of the answer
     */
    private function answer(PageContext $page, int $status, string $body, string $type): Response
    {
        $response = new Response($body, $status, ['Content-Type' => $type]);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        if ($status === 200) {
            // The three lines are the page's own: without them the session's `no-cache` lines would stay beside `max-age`
            $page->setCaching([
                'Cache-Control' => 'public, max-age=' . self::KEEP_SECONDS,
                'Pragma' => 'public',
                'Expires' => HttpDate::format(time() + self::KEEP_SECONDS),
            ]);
        }

        return $response;
    }
}
