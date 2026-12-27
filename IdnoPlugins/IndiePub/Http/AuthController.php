<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Http;

use Idno\Entities\User;
use Idno\Http\Controller\Session\SignIn;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateHelpers;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\IndiePub\Service\Clients;
use IdnoPlugins\IndiePub\Service\Codes;
use IdnoPlugins\IndiePub\Service\Grant;
use IdnoPlugins\IndiePub\Service\Members;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The IndieAuth authorization endpoint (`/indieauth/auth/`). A GET is the page where the signed-in member approves an app's sign-in (the approval itself
 * is posted to `/indieauth/approve/`, `ApproveController`); a visitor is sent to the login page first. A POST is the app redeeming the code it was given,
 * for the member's address: it carries no session and no form token, and the code is what vouches for it (`Codes`).
 */
#[AsController]
final class AuthController
{
    /**
     * @param PageRenderer $renderer Draws the pages and redirects
     * @param Members $members Looks up members
     * @param Clients $clients Reads and checks the app that asks for sign-in
     * @param Codes $codes Makes and redeems the authorization codes
     * @param SiteAddresses $addresses The site's addresses
     * @param SignIn $signIn Sends a visitor to sign in and back
     * @param TemplateHelpers $helpers Helpers a template draws with
     * @param TemplateTranslation $translation Translates the page's texts
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Clients $clients,
        private readonly Codes $codes,
        private readonly SiteAddresses $addresses,
        private readonly SignIn $signIn,
        private readonly TemplateHelpers $helpers,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * The authorization page. A signed-in member sees what the app asks for and can approve it. A visitor is sent to sign in first, and a request with unacceptable addresses is refused.
     */
    #[Route('/{lead}indieauth/auth{slash}', name: 'auth', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\IndieAuth\Auth', publicOnPrivateSite: true)]
    public function consent(PageContext $page): Response
    {
        $page->addHeader('IndieAuth', 'authorization_endpoint');

        $me = $page->input('me');
        $clientId = $page->input('client_id');
        $redirectUri = $page->input('redirect_uri');
        $state = $page->input('state');
        // A list (`scope[]=`) is no scope: the page asks for a sign-in only
        $scope = $page->input('scope');
        $scope = is_string($scope) ? $scope : null;
        $challenge = $page->input('code_challenge');
        $method = $page->input('code_challenge_method');

        if (empty($me)) {
            return $this->answer($page, 403, '"me" parameter must be provided.');
        }

        // Not signed in: the member signs in, then comes back here
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->redirect($page, $this->signIn->loginAddress($this->helpers->currentUrlFor($page->requestUri())));
        }

        // The same rule as the approval itself: the member's own address, or the site's
        $own = (string) $member->getIndieAuthURL();
        if (!is_string($me) || !$this->clients->isAddressOfMember($me, $own, $this->addresses->displayUrl())) {
            $given = htmlspecialchars(is_string($me) ? $me : '', ENT_QUOTES, 'UTF-8');

            return $this->answer($page, 403, $this->translation->translate('"%s" does not match the logged in user "%s".', [$given, htmlspecialchars($own, ENT_QUOTES, 'UTF-8')]));
        }

        $problem = $this->clients->refusal(is_string($clientId) ? $clientId : null, is_string($redirectUri) ? $redirectUri : null)
            ?? $this->codes->challengeError($challenge, $method);
        if ($problem !== null) {
            return $this->answer($page, 400, $problem);
        }

        $vars = [
            'me' => $own,
            'client_id' => $clientId,
            'pretty_id' => preg_replace('/^https?:\/\//', '', (string) $clientId),
            'scope' => $scope,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => $method,
        ];

        return $this->renderer->page($page, [
            'title' => empty($scope) ? $this->translation->translate('Authenticate') : $this->translation->translate('Authorize'),
            'body' => $this->renderer->template('indiepub/auth', $vars),
        ] + $vars);
    }

    #[Route('/{lead}indieauth/auth{slash}', name: 'auth_redeem', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(
        name: 'IdnoPlugins\IndiePub\Pages\IndieAuth\Auth',
        publicOnPrivateSite: true,
        methods: ['POST'],
        formTokenReplacedBy: 'the authorization code, single-use, bound to the client and redirect address it was issued for, and the PKCE verifier when one was sent',
    )]
    /**
     * Trades an authorization code for the member's address, so an app can finish a sign-in. A code works once, for the app and return address it was issued for.
     */
    public function redeem(PageContext $page): Response
    {
        $page->addHeader('IndieAuth', 'authorization_endpoint');

        $grant = $this->codes->redeem($page->input('code'), $page->input('client_id'), $page->input('redirect_uri'), $page->input('code_verifier'));
        if ($grant instanceof Grant) {
            // the member's address as the site has it now, whatever address an earlier release stored with the code
            $member = User::getByID($grant->userId);
            if ($member instanceof User) {
                return $this->json($page, 200, ['scope' => $grant->scope, 'me' => $member->getIndieAuthURL()]);
            }

            return $this->json($page, 400, ['error' => Codes::UNRECOGNISED]);
        }

        return $this->json($page, 400, ['error' => $grant !== '' ? $grant : 'Invalid auth code']);
    }

    /**
     * A plain answer: the site's own sentence (with a value of the request in it only escaped), as the page's default type.
     */
    private function answer(PageContext $page, int $status, string $text): Response
    {
        $page->setStatus($status);
        $response = new Response($text, $status);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * Answers with a JSON object.
     *
     * @param PageContext $page The request being answered
     * @param int $status The HTTP status
     * @param array<string, string> $body The members of the JSON object
     */
    private function json(PageContext $page, int $status, array $body): Response
    {
        $page->setStatus($status);
        $response = new Response((string) json_encode($body), $status, ['Content-Type' => 'application/json']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
