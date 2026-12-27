<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\IndiePub\Service\Clients;
use IdnoPlugins\IndiePub\Service\Codes;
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
    /**
     * Takes the renderer and the services that find members, clients and addresses, issue authorization codes and translate text.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Clients $clients,
        private readonly SiteAddresses $addresses,
        private readonly Codes $codes,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    #[Route('/{lead}indieauth/approve{slash}', name: 'approve', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    // An account page: the approval is the member's own consent in a browser, so a signed API request (a key, not the member) never reaches it
    /**
     * Issues an authorization code for the signed-in member and sends the browser back to the app with it.
     *
     * A request whose `client_id` and `redirect_uri` are not acceptable (see `Clients::refusal()`), or whose `me` names
     * another member, is refused and nothing is issued.
     */
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\IndieAuth\Approve', publicOnPrivateSite: true, accountPage: true, methods: ['POST'])]
    public function __invoke(PageContext $page): Response
    {
        // The gate lets nobody else in
        $member = $this->members->current() ?? throw new \LogicException('An approval is only made by a signed-in member.');

        // A field that is present but is not text (`me[]=...`) is not a value of the right kind: it is refused as the checks below refuse it
        $me = $page->input('me');
        $clientId = $page->input('client_id');
        $redirectUri = $page->input('redirect_uri');
        $codeChallenge = $page->input('code_challenge');
        $codeChallengeMethod = $page->input('code_challenge_method');
        $state = $page->text('state');
        $scope = $page->text('scope');

        // The code is issued for the member's own address, whatever the form says
        $own = (string) $member->getIndieAuthURL();
        if ((!is_string($me) && $me !== null) || !$this->clients->isAddressOfMember($me, $own, $this->addresses->displayUrl())) {
            return $this->refused($page, 403, $this->translation->translate('You can only approve a sign-in as yourself.'));
        }

        $problem = $this->clients->refusal(is_string($clientId) ? $clientId : null, is_string($redirectUri) ? $redirectUri : null) ?? $this->codes->challengeError($codeChallenge, $codeChallengeMethod);
        if ($problem !== null) {
            return $this->refused($page, 400, $problem);
        }

        $code = $this->codes->issue($member, (string) $clientId, (string) $redirectUri, $scope, $state, (string) $codeChallenge, (string) $codeChallengeMethod);

        // The address is the client's own (`Clients::refusal()` checked it against the client_id): it is not made to stay on this site, as a redirect
        // built from a request's address is (`RedirectTarget::sanitize()` would refuse every client)
        $location = $redirectUri . (str_contains((string) $redirectUri, '?') ? '&' : '?') . http_build_query([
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
