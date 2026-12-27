<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Session\SignIn;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The current-user page (`/currentUser`), GET and POST: the profile of the member this request is made by, the one an API client asks "who am I" of (a
 * signed request is answered about the member that signed it, whatever cookie it carries). A POST has the session's form token checked by the page's
 * lifecycle, a signed request needs none. No `#[IsGranted]`: when nobody is signed in the answer is the site's 404 page, as the page always answered. What it asks the site is `SignIn`.
 */
#[AsController]
final class CurrentUserController
{
    /** Takes the page renderer, the sign-in the request was made with, and the translation. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly SignIn $signIn,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /**
     * Tells an API client who the request is made by: the member's profile, drawn as a permalink. A POST is answered as a GET (an API contract). A request
     * from nobody is the site's 404 page.
     */
    #[Route('/{lead}currentUser{slash}', name: 'idno_current_user', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'Idno\Pages\Session\CurrentUser', methods: ['GET', 'POST'])]
    public function show(PageContext $page): Response
    {
        $user = $this->signIn->currentUser();
        if ($user === null) {
            return $this->renderer->notFound($page);
        }

        $page->setPermalink(); // This is a permalink

        $title = $this->signIn->userTitle($user);

        return $this->renderer->page($page, [
            'title' => $title,
            'body' => $this->renderer->template('entity/User/profile', ['user' => $user]),
            // translators: %1$s is the title of the site, %2$s is the name of the member: "The Example Community profile for Ada"
            'description' => $this->translation->translate('The %1$s profile for %2$s', [$this->signIn->siteTitle(), $title]),
        ]);
    }
}
