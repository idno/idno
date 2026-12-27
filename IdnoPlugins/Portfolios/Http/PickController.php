<?php

declare(strict_types=1);

namespace IdnoPlugins\Portfolios\Http;

use Idno\Common\Entity;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Http\RedirectTarget;
use Idno\Templating\TemplateTranslation;
use IdnoPlugins\Portfolios\Portfolio;
use IdnoPlugins\Portfolios\Service\Members;
use IdnoPlugins\Portfolios\Service\Portfolios;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The picker a member reaches from the menu of one of their own posts: `/portfolio/pick?object=<post id>`, a list of their portfolios, ticked where the post
 * is in one, and a field to make a new one. Saving it (a POST with the form token) puts the post into the ticked portfolios, takes it out of the others,
 * and makes the new portfolio as a draft.
 *
 * Only the member's own post, and only the member's own portfolios: ids in the request that are someone else's change nothing.
 */
#[AsController]
#[IsGranted('ROLE_USER')]
final class PickController
{
    /**
     * Builds the controller with what draws the page, finds the member and their portfolios, translates and says, and gives the site's addresses.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Members $members,
        private readonly Portfolios $portfolios,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * Draws the picker on a GET, and on a POST puts the post into the ticked portfolios and takes it out of the others.
     */
    #[Route('/{lead}portfolio/pick{slash}', name: 'pick', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
    #[SitePage(name: 'IdnoPlugins\Portfolios\Pages\Pick', methods: ['GET', 'POST'])]
    public function __invoke(PageContext $page): Response
    {
        $member = $this->members->current();
        if ($member === null) {
            return $this->renderer->denied($page);
        }
        $post = $this->portfolios->post($page->text('object'));
        if ($post === null) {
            return $this->renderer->notFound($page);
        }
        $probe = new Portfolio();
        $probe->setOwner($member);
        if ((string) $post->getOwnerID() !== (string) $member->getID() || !$post->canEdit() || !$probe->accepts($post)) {
            return $this->renderer->denied($page);
        }

        return $page->request()->isMethod('POST') ? $this->save($page, $member, $post) : $this->form($page, $member, $post);
    }

    /**
     * Draws the picker: the member's portfolios, which of them hold the post, and a field for a new one.
     *
     * @param PageContext        $page   The request's page
     * @param \Idno\Entities\User $member The signed-in member, who owns the post
     * @param Entity             $post   The post to put in or take out of portfolios
     */
    private function form(PageContext $page, \Idno\Entities\User $member, Entity $post): Response
    {
        $title = $this->translation->translate('Add to portfolio');
        $about = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) ($post->getTitle() ?: $post->getShortDescription(12))), ENT_QUOTES, 'UTF-8')));

        return $this->renderer->page($page, [
            'title' => $title,
            'body' => $this->renderer->template('portfolios/pick', [
                'post_id' => (string) $post->getID(),
                'about' => mb_strimwidth($about, 0, 90, '…', 'UTF-8'),
                'portfolios' => array_map(static fn (Portfolio $portfolio): array => [
                    'id' => (string) $portfolio->getID(),
                    'name' => (string) $portfolio->getTitle(),
                    'draft' => $portfolio->getPublishStatus() === 'draft',
                    'in' => $portfolio->hasItem((string) $post->getID()),
                ], $this->portfolios->forOwner($member)),
                'return' => $this->back($page, $post, $page->text('return') !== '' ? $page->text('return') : (string) $page->request()->headers->get('Referer', '')),
                'heading' => $title,
                'max_name' => Portfolio::MAX_NAME,
            ]),
        ]);
    }

    /**
     * Puts the post into the portfolios that were ticked and takes it out of the others, makes a new draft portfolio when a name was typed, says what
     * happened, and sends the member back.
     *
     * @param PageContext        $page   The request's page
     * @param \Idno\Entities\User $member The signed-in member, who owns the post
     * @param Entity             $post   The post being sorted into portfolios
     */
    private function save(PageContext $page, \Idno\Entities\User $member, Entity $post): Response
    {
        $postId = (string) $post->getID();
        $chosen = $page->input('portfolios');
        $chosen = is_array($chosen) ? array_values(array_filter($chosen, 'is_string')) : [];
        $added = 0;
        $removed = 0;
        $full = false;

        foreach ($this->portfolios->forOwner($member) as $portfolio) {
            if ((string) $portfolio->getOwnerID() !== (string) $member->getID() || !$portfolio->canEdit()) {
                continue;
            }
            $wanted = in_array((string) $portfolio->getID(), $chosen, true);
            if ($wanted && !$portfolio->hasItem($postId)) {
                if ($portfolio->addItem($post) && $portfolio->save()) {
                    $added++;
                } else {
                    $full = true;
                }
            } elseif (!$wanted && $portfolio->hasItem($postId)) {
                if ($portfolio->removeItem($postId) && $portfolio->save()) {
                    $removed++;
                }
            }
        }

        $newName = $page->text('new_name');
        if (trim($newName) !== '' && !$this->portfolios->mayMakeAnother($member)) {
            $this->messages->addError(htmlspecialchars($this->translation->translate('You can have %d portfolios at most. Delete one to make another.', [Portfolio::MAX_PORTFOLIOS]), ENT_QUOTES));
        } elseif (trim($newName) !== '') {
            $portfolio = new Portfolio();
            $portfolio->setOwner($member);
            $portfolio->setPublishStatus('draft');
            if ($portfolio->setName($newName) && $portfolio->addItem($post) && $portfolio->save()) {
                $added++;
                $this->messages->add(htmlspecialchars($this->translation->translate('Your new portfolio is a draft. Publish it when it is ready.'), ENT_QUOTES));
            }
        }

        if ($full) {
            $this->messages->addError(htmlspecialchars($this->translation->translate('A portfolio holds %d posts at most.', [Portfolio::MAX_ITEMS]), ENT_QUOTES));
        }
        if ($added > 0 || $removed > 0) {
            $this->messages->add(htmlspecialchars($this->translation->translate('Your portfolios were updated.'), ENT_QUOTES));
        }

        return $this->renderer->redirect($page, $this->back($page, $post, $page->text('return')));
    }

    /** Where to go back to: an address of this site, and never the picker itself or the home page (the post's own page then). */
    private function back(PageContext $page, Entity $post, string $address): string
    {
        $home = $this->addresses->displayUrl();
        $return = RedirectTarget::sanitize($address, $home, $this->addresses->configuredUrl());
        if (str_contains($return, 'portfolio/pick') || rtrim($return, '/') === rtrim($home, '/')) {
            return (string) $post->getDisplayURL();
        }

        return $return;
    }
}
