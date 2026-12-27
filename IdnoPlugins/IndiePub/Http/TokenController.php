<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Http;

use Idno\Entities\User;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use IdnoPlugins\IndiePub\Service\Codes;
use IdnoPlugins\IndiePub\Service\Grant;
use IdnoPlugins\IndiePub\Service\Tokens;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The IndieAuth token endpoint (`/indieauth/token/`), for apps, which carry no session and no form token. A GET describes the access token the request
 * carries (`Authorization: Bearer ...`): the member's address, the app and the scope. A POST trades an authorization code that granted a scope for an
 * access token; the code is what vouches for it (`Codes`).
 */
#[AsController]
final class TokenController
{
    /**
     * @param Codes $codes finds and redeems authorization codes
     * @param Tokens $tokens makes and looks up access tokens
     */
    public function __construct(
        private readonly Codes $codes,
        private readonly Tokens $tokens,
    )
    {
    }

    /**
     * Describes the access token the request carries in its `Authorization` header: the member's address, the app and the scope. An unknown token is refused.
     */
    #[Route('/{lead}indieauth/token{slash}', name: 'token', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\IndieAuth\Token', publicOnPrivateSite: true)]
    public function verify(PageContext $page): Response
    {
        $header = (string) $page->request()->headers->get('Authorization', '');
        if ($header !== '') {
            $owner = $this->tokens->ownerOf(trim(str_replace('Bearer', '', $header)));
            if ($owner !== null) {
                // A token belongs to the member who holds it: "me" is the member's address as the site has it now, first as it always was, whatever an earlier
                // release stored with the token
                $data = ['me' => $owner->user->getIndieAuthURL()] + array_diff_key($owner->stored, ['me' => true]);

                return $this->answer($page, 200, http_build_query($data));
            }
        }

        return $this->answer($page, 404, 'Client mismatch.');
    }

    #[Route('/{lead}indieauth/token{slash}', name: 'token_issue', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(
        name: 'IdnoPlugins\IndiePub\Pages\IndieAuth\Token',
        publicOnPrivateSite: true,
        methods: ['POST'],
        formTokenReplacedBy: 'the authorization code, as for the authorization endpoint',
    )]
    /**
     * Trades an authorization code that granted a scope for an access token. A code granted with no scope gets none, because it only identifies the member.
     */
    public function issue(PageContext $page): Response
    {
        $grant = $this->codes->redeem($page->input('code'), $page->input('client_id'), $page->input('redirect_uri'), $page->input('code_verifier'));

        // A code granted with no scope identifies the member and nothing more: the IndieAuth specification forbids an access token for it
        if ($grant instanceof Grant && trim($grant->scope) === '') {
            $grant = 'this code was issued without a scope, so no access token can be issued for it';
        }
        $member = $grant instanceof Grant ? User::getByID($grant->userId) : null;
        if (!$grant instanceof Grant || !$member instanceof User) {
            return $this->answer($page, 400, $grant instanceof Grant ? Codes::UNRECOGNISED : $grant);
        }

        $token = $this->tokens->issue($member, $grant);
        $page->setStatus(200);
        $response = new Response((string) json_encode([
            'access_token' => $token,
            'scope' => $grant->scope,
            'me' => $member->getIndieAuthURL(),
        ]), 200, ['Content-Type' => 'application/json']);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * A plain answer, as the page's default type: the site's own sentence, or the form-encoded description of a token.
     */
    private function answer(PageContext $page, int $status, string $text): Response
    {
        $page->setStatus($status);
        $response = new Response($text, $status);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
