<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use IdnoPlugins\IndiePub\Pages\IndieAuth\Auth;
use IdnoPlugins\IndiePub\Service\Clients;
use IdnoPlugins\IndiePub\Service\Members;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What the member's browser posts when they approve an app's sign-in request (`/indieauth/approve/`): a code is issued and the browser is sent back to
 * the app with it. The code vouches for the member who approved and for nobody else: it is always issued for the member's own address, and a `me` that
 * names another member is refused. Where the code goes is checked first: `client_id` and `redirect_uri` are web addresses of one origin (`Clients`).
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class ApproveController
{
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Clients $clients,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    #[Route('/{lead}indieauth/approve{slash}', name: 'approve', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\IndieAuth\Approve', publicOnPrivateSite: true, methods: ['POST'])]
    public function __invoke(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->refused($page, 403, 'You must be logged in to approve IndieAuth requests.');
        }

        $me = $page->text('me');
        $clientId = $page->text('client_id');
        $redirectUri = $page->text('redirect_uri');
        $state = $page->text('state');
        $scope = $page->text('scope');
        $codeChallenge = $page->text('code_challenge');
        $codeChallengeMethod = $page->text('code_challenge_method');

        // The code is issued for the member's own address, whatever the form says
        $own = (string) $member->getIndieAuthURL();
        if (!$this->clients->isAddressOfMember($me, $own, $this->addresses->displayUrl())) {
            return $this->refused($page, 403, 'You can only approve a sign-in as yourself.');
        }

        $problem = $this->clients->refusal($clientId, $redirectUri) ?? Auth::challengeError($codeChallenge, $codeChallengeMethod);
        if ($problem !== null) {
            return $this->refused($page, 400, $problem);
        }

        $code = Auth::issueCode($member, [
            'me' => $own,
            'redirect_uri' => $redirectUri,
            'scope' => $scope,
            'state' => $state,
            'client_id' => $clientId,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
        ]);

        // The address is the client's own (`Clients::refusal()` checked it against the client_id): it is not made to stay on this site, as a redirect
        // built from a request's address is (`RedirectTarget::sanitize()` would refuse every client)
        $location = $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query([
            'code' => $code,
            'state' => $state,
            'me' => $own,
        ]);

        return $this->renderer->redirect($page, $location);
    }

    /**
     * A refusal: the reason, as text. Every reason is the site's own fixed sentence, so no request value is in the answer.
     */
    private function refused(PageContext $page, int $status, string $reason): Response
    {
        $page->setStatus($status);
        $response = new Response($reason, $status);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
