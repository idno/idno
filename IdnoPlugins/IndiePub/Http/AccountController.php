<?php

declare(strict_types=1);

namespace IdnoPlugins\IndiePub\Http;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\IndiePub\Service\Authorisations;
use IdnoPlugins\IndiePub\Service\Clients;
use IdnoPlugins\IndiePub\Service\Members;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The member's list of the apps that may post for them (`/account/indiepub/`), and the two things a member does there: give an app a token by hand
 * (add) and take one away (revoke). The tokens are credentials, so the list is drawn on a copy of the page's template and they are no variable of the
 * page (a page's JSON output prints every variable). A signed API request never reaches these pages: they are account pages.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class AccountController
{
    /** Takes the page renderer, the member's stored apps and tokens, the translation, session messages and the site's addresses. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Authorisations $authorisations,
        private readonly Clients $clients,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * The member's list of apps that may post for them, with the token each one holds.
     */
    #[Route('/{lead}account/indiepub{slash}', name: 'account', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\Account', accountPage: true)]
    public function index(PageContext $page): Response
    {
        $member = $this->members->current();

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('IndiePub accounts'),
            'body' => $this->renderer->templateOnACopy('account/indiepub', ['tokens' => $member === null ? [] : $this->authorisations->tokensOf($member)]),
        ]);
    }

    /**
     * Gives an app a token by hand, from a client address and a return address the member typed. Both are checked the way an approval's are.
     */
    #[Route('/{lead}account/indiepub/add{slash}', name: 'add', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\Add', accountPage: true, methods: ['POST'])]
    public function add(PageContext $page): Response
    {
        $member = $this->members->current();
        $clientId = $page->text('client_id');
        $redirectUri = $page->text('redirect_uri');
        $refusal = null;

        // The messages are the site's own fixed text: nothing a person sent is in one
        if ($clientId === '') {
            $this->messages->addError($this->translation->translate("Client ID can't be blank."));
        }
        if ($redirectUri === '') {
            $this->messages->addError($this->translation->translate("Redirect URI can't be blank."));
        }
        if ($clientId !== '' && $redirectUri !== '') {
            // The token is for an app that owns the return address it names, as an approval's code is
            $refusal = $this->clients->refusal($clientId, $redirectUri);
            if ($refusal !== null) {
                $this->messages->addError(htmlspecialchars($refusal, ENT_QUOTES, 'UTF-8'));
            }
        }

        if ($member !== null && $clientId !== '' && $redirectUri !== '' && $refusal === null) {
            $this->authorisations->add($member, $clientId, $redirectUri);
        }

        return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'account/indiepub/');
    }

    /**
     * Takes one of the member's tokens away, so the app that held it can no longer post. A token the member does not hold revokes nothing.
     */
    #[Route('/{lead}account/indiepub/revoke{slash}', name: 'revoke', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\IndiePub\Pages\Revoke', accountPage: true, methods: ['POST'])]
    public function revoke(PageContext $page): Response
    {
        $member = $this->members->current();
        // The token is taken as text, and only a non-empty string can be one: anything else revokes nothing
        $token = $page->text('token');

        if ($token === '') {
            $this->messages->addError($this->translation->translate('Nothing to revoke.'));
        } elseif ($member === null || !$this->authorisations->revoke($member, $token)) {
            $this->messages->addError($this->translation->translate('No IndiePub account with that token.'));
        }

        return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'account/indiepub/');
    }
}
