<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Content;

use Idno\Common\Entity;
use Idno\Core\UrlValidator;
use Idno\Http\Controller\Permalink\PostDeletion;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\RedirectTarget;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The form and the delete of every content type that registers its addresses with `PageHandler::addContentEditRoute()` and `addContentDeleteRoute()`: one implementation for all of them.
 * The content type is the one the address the legacy router matched was registered for, never anything in the request.
 *
 * The order of each page is its rule, and nothing of the request is read into a post before the site says the member may edit it: a post the address names
 * that is not there, that the member may not read, or that is of another type is the missing page (and nothing is stored); a stored post the member may not
 * edit is refused; then the form is drawn, or saved. A form that cannot be saved is drawn again, with what was typed, at 400.
 */
final class ContentPages
{
    /** What the share redirect carries is bounded, because the shared page is another server's: bytes of the words, of an address, of the form's text, and the reply targets (their number and size). */
    private const SHARE_TITLE_BYTES = 300;
    private const SHARE_ADDRESS_BYTES = 2000;
    private const SHARE_BODY_BYTES = 2000;
    private const SHARE_TARGETS = 10;
    private const SHARE_TARGET_BYTES = 500;
    /** The longest redirect address the share page sends, encoded: a proxy refuses a header much longer than this. */
    private const SHARE_LOCATION_BYTES = 4000;

    /**
     * Builds the pages with what they draw, edit, delete, say and share through.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly ContentEditing $editing,
        private readonly PostDeletion $deletion,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly TemplateTranslation $translation,
        private readonly PlaceLookup $places,
        private readonly Sharing $sharing,
    )
    {
    }

    /**
     * The content type's form: for a new post, or for the stored post the id names.
     *
     * @param  PageContext $page The request's page
     * @param  string|null $id   The id of the post to edit, or null for a new post
     * @return Response The form, the not-found page when the address names no post of this type the member may read, or the refusal when they may not edit it
     */
    public function form(PageContext $page, ?string $id): Response
    {
        $type = $this->editing->contentTypeFor($page);
        if ($type === null) {
            return $this->renderer->notFound($page);
        }
        $post = $this->postFor($page, $type, $id);
        if ($post instanceof Response) {
            return $post;
        }

        return $this->drawForm($page, $type, $post);
    }

    /**
     * What a POST of the form does: the post is read from the form and saved, and the member is sent to it (a draft: to their drafts; a form that names
     * where to go next: there, if it is on this site); a form that cannot be saved is drawn again at 400.
     *
     * @param  PageContext $page The request's page
     * @param  string|null $id   The id of the post being edited, or null for a new post
     * @return Response A redirect to where the member goes next, or the form again at 400
     */
    public function save(PageContext $page, ?string $id): Response
    {
        $type = $this->editing->contentTypeFor($page);
        if ($type === null) {
            return $this->renderer->notFound($page);
        }
        $post = $this->postFor($page, $type, $id);
        if ($post instanceof Response) {
            return $post;
        }
        if (!$this->editing->saveFromInput($post)) {
            return $this->drawForm($page, $type, $post, 400);
        }
        if ($this->editing->isDraft($post)) {
            $this->messages->add($this->translation->translate('Your draft has been saved.'));

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'drafts/');
        }
        $forward = $page->input('forward-to') === null ? $this->editing->displayUrl($post) : $page->text('forward-to');

        return $this->renderer->redirect($page, RedirectTarget::sanitize($forward, $this->addresses->displayUrl(), $this->addresses->configuredUrl()));
    }

    /**
     * What a POST of a post's delete address does: only who may delete the post deletes it (`PostDeletion`), only a post of the content type the address is
     * for, and the member is sent back where they came from, unless that was the post itself.
     *
     * @param  PageContext $page The request's page
     * @param  string      $id   The id of the post to delete
     * @return Response A redirect, or the page that refuses the delete or says there is no such post
     */
    public function delete(PageContext $page, string $id): Response
    {
        $post = $id === '' ? null : $this->editing->post($id);
        $refusal = $this->deletion->refusal($page, $post);
        if ($refusal !== null) {
            return $refusal;
        }
        \assert($post instanceof Entity);
        $type = $this->editing->contentTypeFor($page);
        if ($type === null || !$this->editing->isOfType($post, $type)) {
            return $this->renderer->notFound($page);
        }

        return $this->remove($page, $post);
    }

    /**
     * The form of any post, at `/edit/<id>`, drawn by the post itself: a post that is not there, or that the member may not read, sends them home (the
     * address does not tell which posts exist); one they may not edit sends them to the post.
     *
     * @param  PageContext $page The request's page
     * @param  string      $id   The id of the post to edit
     * @return Response The edit form of the post, or a redirect
     */
    public function editAny(PageContext $page, string $id): Response
    {
        $post = $this->editing->post($id);
        if ($post === null || !$this->editing->canRead($post)) {
            return $this->renderer->redirect($page);
        }
        if (!$this->editing->canEdit($post)) {
            return $this->renderer->redirect($page, $this->editing->displayUrl($post));
        }
        $page->setOwner($this->editing->owner($post));
        $this->editing->releaseSession();
        $body = $this->renderer->template('entity/editwrapper', ['object' => $post]);

        return $this->renderer->page($page, ['body' => $body, 'title' => $this->editing->title($post)]);
    }

    /**
     * What a POST of `/delete/<id>` does: any kind of post, deleted by the one rule of every delete (`PostDeletion`: an account only by an administrator's
     * session, never one's own or the last administrator's; any other post only by who may edit it); a post that is not there is answered as one the member
     * may not read is.
     *
     * @param  PageContext $page The request's page
     * @param  string      $id   The id of the post to delete
     * @return Response A redirect, or the page that refuses the delete
     */
    public function deleteAny(PageContext $page, string $id): Response
    {
        $post = $this->editing->post($id);
        $refusal = $this->deletion->refusal($page, $post);
        if ($refusal !== null) {
            return $refusal;
        }

        return $this->remove($page, $post);
    }

    /**
     * What a POST of `/attachment/<post>/<file>` does: a file is taken off a post only by a member who may edit THAT post, and only when the file is one of that
     * post's own attachments (the two ids in the address are never trusted apart); the post is saved only if something was removed; the member goes back
     * where they came from.
     *
     * @param  PageContext $page The request's page
     * @param  string      $id   The id of the post the file is attached to
     * @param  string      $file The id of the attached file to take off
     * @return Response A redirect back, or the page that says the post is gone or refuses the member
     */
    public function deleteAttachment(PageContext $page, string $id, string $file): Response
    {
        $post = $this->editing->post($id);
        if ($post === null || !$this->editing->canRead($post)) {
            $this->messages->add($this->translation->translate("We couldn't find the post."));

            return $this->renderer->gone($page);
        }
        if (!$this->editing->canEdit($post)) {
            return $this->renderer->denied($page);
        }
        if ($this->editing->deleteAttachment($post, $file)) {
            $this->editing->save($post);
        }

        return $this->renderer->redirect($page, $this->addresses->back($page));
    }

    /**
     * Deletes a post the requester may delete, says so, and sends them on (`afterDelete()`).
     *
     * @param  PageContext $page The request's page
     * @param  Entity      $post The post to delete
     * @return Response A redirect to where the member goes after a delete
     */
    private function remove(PageContext $page, Entity $post): Response
    {
        $own = $this->editing->ownAddresses($post);
        $draft = $this->editing->isDraft($post);
        $title = htmlspecialchars($this->editing->title($post), ENT_QUOTES, 'UTF-8');
        if ($this->editing->delete($post)) {
            $this->messages->add($this->translation->translate('%s was deleted.', [$title]));
        } else {
            $this->messages->addError($this->translation->translate("We couldn't delete %s.", [$title]));
        }

        return $this->renderer->redirect($page, $this->afterDelete($page, $own, $draft));
    }

    /**
     * What the check-in form asks of a place lookup (`PlaceLookup`, which holds the rules that keep the lookup within the usage policy of the server it
     * asks), when the member asks for it: `q` (the place as typed) finds a position, `lat` and `long` find the name and address at a position. JSON with
     * `status` `ok`, `off`, `unavailable` or `busy` (a 429, try again in a moment). A request with nothing to look up, and any request that is not a script's
     * GET (a HEAD, a page opened in the browser), is answered with nothing and asks no one; a position that is no latitude and longitude is a 400. Never
     * cached by anyone but the site.
     *
     * @param  PageContext $page The request's page
     * @return Response The JSON answer, an empty answer, or a 400 for a bad position
     */
    public function geocode(PageContext $page): Response
    {
        $text = $page->text('q');
        $latitude = $page->text('lat');
        $longitude = $page->text('long');
        if ($text === '' && ($latitude === '' || $longitude === '')) {
            return new Response('');
        }
        $page->setCaching(['Cache-Control' => 'private, no-store']);
        if ($page->request()->getRealMethod() !== 'GET' || !$page->isXhr()) {
            return new Response('');
        }
        if ($text === '') {
            $valid = preg_match('~\A-?\d{1,3}(?:\.\d{1,15})?\z~', $latitude) === 1 && preg_match('~\A-?\d{1,3}(?:\.\d{1,15})?\z~', $longitude) === 1
                && abs((float) $latitude) <= 90 && abs((float) $longitude) <= 180;
            if (!$valid) {
                return $this->json(['error' => 'invalid_request'], 400);
            }
        }
        // The lookup waits for another server for some seconds: the member's other requests are not held up meanwhile
        $this->editing->releaseSession();
        $found = $text !== '' ? $this->places->search($text) : $this->places->at((float) $latitude, (float) $longitude);
        if ($found['status'] === 'busy') {
            $response = $this->json($found, 429);
            $response->headers->set('Retry-After', '1');

            return $response;
        }

        return $this->json($found, 200);
    }

    /**
     * What the share bookmarklet's page does: it works out what the member is sharing (the address, from `share_url` or else `url`, cleaned of what a mobile
     * app puts around it; the words, from `share_title` or else `title`) and what kind of post fits (the `share_type` when a content type is registered for it,
     * else what the shared page is: a `reply` to an `h-entry`, an `rsvp` to an `h-event`, else a `note`), and sends the member to that content type's form,
     * at the form's own address, with what the form is filled with in its query. A kind of post no content type is registered for is said so. The redirect only
     * ever goes to an address the content type gave, its query is built from text, and the whole address is at most `SHARE_LOCATION_BYTES` encoded (the words
     * and then the reply targets are shortened to fit; a shared address that alone cannot fit is refused with the page's note). A HEAD makes no fetch: where the
     * `share_type` names a content type it answers the redirect a GET would; where only the fetch of the shared page would decide the kind, it answers the note form's.
     *
     * @param  PageContext $page The request's page
     * @return Response A redirect to the form of the kind of post chosen, or the share page when there is none or the address is too long
     */
    public function share(PageContext $page): Response
    {
        $url = $page->text('share_url') !== '' ? $page->text('share_url') : $page->text('url');
        $title = self::cut($page->text('share_title') !== '' ? $page->text('share_title') : $page->text('title'), self::SHARE_TITLE_BYTES);
        $type = $page->text('share_type');

        // remove cruft added by mobile apps
        if (preg_match('~\b(?:f|ht)tps?://[^\s]+\b~i', $url, $matches) === 1) {
            $url = $matches[0];
        }
        $url = self::cut($url, self::SHARE_ADDRESS_BYTES);
        $short = self::cut($this->sharing->shortUrl($url), self::SHARE_ADDRESS_BYTES);

        $targets = [];
        if ($page->request()->isMethod('HEAD')) {
            // A HEAD asks only where the share goes: it is not made to fetch another server's page
            $shareType = $type !== '' && $this->sharing->editUrlFor($type) !== null ? $type : 'note';
        } elseif ($type === '' || $this->sharing->editUrlFor($type) === null) {
            // The shared page is fetched, which waits for another server: the member's other requests are not held up meanwhile
            $this->editing->releaseSession();
            $shareType = $this->sharing->postTypeOf($url);
            $targets = self::sharedTargets($this->sharing->replyTargetsOf($url));
        } else {
            $shareType = $type;
        }
        $hideNav = $page->text('via') === 'ff_social';

        $form = $this->sharing->editUrlFor($shareType);
        $refused = fn (bool $tooLong = false): Response => $this->renderer->page($page, [
            'title' => $this->translation->translate('Share'),
            'body' => $this->renderer->template('entity/share', ['share_type' => $shareType, 'content_type' => null, 'sharing' => true, 'too_long' => $tooLong]),
            'hidenav' => $hideNav,
        ], $tooLong ? 400 : 200);
        if ($form === null) {
            return $refused();
        }

        // The redirect's whole address is bounded (the query's encoding makes a byte of `/`, `%` or a letter outside ASCII three to nine), by shortening
        // what the shared page supplied: the words first, then the reply targets. The shared address itself is never cut: one that cannot fit is refused.
        $shareUrl = $page->text('share_url') !== '' ? self::cut($page->text('share_url'), self::SHARE_ADDRESS_BYTES) : '';
        $names = $shareType === 'note' ? [] : $this->namesToAnswer($url, $targets, $title);
        $words = $shareType === 'note' ? $title : implode(' ', $names) . ($names === [] ? '' : ' ');
        $build = function (string $words, array $targets) use ($shareType, $form, $url, $short, $shareUrl, $hideNav): string {
            $query = [];
            if ($shareType === 'note') {
                $query['body'] = self::cut($words . ' ' . $short, self::SHARE_BODY_BYTES);
            } else {
                $query['url'] = $url;
                if ($targets !== []) {
                    $query['syndicatedto'] = $targets;
                }
                if ($words !== '') {
                    $query['body'] = self::cut($words, self::SHARE_BODY_BYTES);
                }
            }
            if ($shareUrl !== '') {
                $query['share_url'] = $shareUrl;
            }
            $query += ['hidenav' => $hideNav ? 1 : '', 'sharing' => 1, 'share_type' => $shareType];

            return $form . (str_contains($form, '?') ? '&' : '?') . http_build_query($query);
        };
        $location = $build($words, $targets);
        while (strlen($location) > self::SHARE_LOCATION_BYTES) {
            if ($words !== '') {
                $words = mb_strcut($words, 0, intdiv(strlen($words), 2), 'UTF-8');
            } elseif ($targets !== []) {
                array_pop($targets);
            } else {
                return $refused(true);
            }
            $location = $build($words, $targets);
        }

        return $this->renderer->redirect($page, $location);
    }

    /**
     * The addresses another page says it was also published at, for the form to carry: only http and https ones, at most `SHARE_TARGETS`, each at most
     * `SHARE_TARGET_BYTES` (the page is another server's: it can list any number of any length, and they go into the redirect's address).
     *
     * @param  list<string> $targets the addresses the page lists
     * @return list<string> the ones that are kept
     */
    private static function sharedTargets(array $targets): array
    {
        $kept = [];
        foreach ($targets as $target) {
            if (count($kept) >= self::SHARE_TARGETS) {
                break;
            }
            if (strlen($target) <= self::SHARE_TARGET_BYTES && UrlValidator::httpUrl($target) !== '') {
                $kept[] = $target;
            }
        }

        return $kept;
    }

    /**
     * At most `$bytes` bytes of the text, cut on a character boundary.
     *
     * @param  string $text  The text to shorten
     * @param  int    $bytes The most bytes to keep
     * @return string The text, or its first bytes when it is longer
     */
    private static function cut(string $text, int $bytes): string
    {
        return strlen($text) <= $bytes ? $text : mb_strcut($text, 0, $bytes, 'UTF-8');
    }

    /**
     * The @-names to start a reply with: the account of a Twitter address among the shared ones, and the names the shared words mention, less the member's own.
     *
     * @param  string       $url     The shared address
     * @param  list<string> $targets the shared addresses
     * @param  string       $title   The shared words, searched for @-names
     * @return list<string> the names, each once
     */
    private function namesToAnswer(string $url, array $targets, string $title): array
    {
        $names = [];
        foreach (array_merge([$url], $targets) as $address) {
            if (!str_contains($address, 'twitter.com')) {
                continue;
            }
            if (preg_match('|https?://([a-z]+\.)?twitter\.com/(#!/)?@?([^/]*)|', $address, $matches) === 1 && !empty($matches[3])) {
                $names[] = '@' . $matches[3];
            }
            if (preg_match_all('|@([^\s^\)]+)|', $title, $matches) > 0) {
                $names = array_merge($names, $matches[0]);
            }
        }
        if ($names === []) {
            return [];
        }
        $mine = array_map(static fn (string $handle): string => '@' . $handle, $this->sharing->twitterHandlesOfMember());

        return array_values(array_unique(array_diff($names, $mine)));
    }

    /**
     * A JSON answer that browsers are told not to sniff.
     *
     * @param  array<string, mixed> $data   the body of the response, printed as JSON
     * @param  int                  $status The HTTP status
     * @return JsonResponse The answer
     */
    private function json(array $data, int $status): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * The post an edit address names, or a new one when it names none; the answer that ends the page when the address names no post of the type the
     * member may read (the missing page), or a stored post the member may not edit (refused).
     *
     * @param  PageContext $page The request's page
     * @param  string      $type The content type the address is for
     * @param  string|null $id   The id of the stored post, or null for a new one
     * @return Entity|Response The post, or the answer that ends the page
     */
    private function postFor(PageContext $page, string $type, ?string $id): Entity|Response
    {
        if ($id === null) {
            return $this->editing->newPost($type, $page);
        }
        $post = $this->editing->post($id);
        if ($post === null || !$this->editing->canRead($post) || !$this->editing->isOfType($post, $type)) {
            return $this->renderer->notFound($page);
        }
        if (!$this->editing->canEdit($post)) {
            return $this->renderer->denied($page);
        }

        return $post;
    }

    /**
     * Draws the content type's form for a post, with the title the type gives it.
     *
     * @param  PageContext $page   The request's page
     * @param  string      $type   The content type the form is for
     * @param  Entity      $post   The post the form shows, new or stored
     * @param  int         $status The HTTP status of the answer; 400 when a form that could not be saved is drawn again
     */
    private function drawForm(PageContext $page, string $type, Entity $post, int $status = 200): Response
    {
        $page->setOwner($this->editing->owner($post));
        $body = $this->renderer->template($this->editing->formTemplate($type), $this->editing->formVariables($type, $post, $page));
        if ($this->editing->drawsInEditWrapper($type)) {
            $body = $this->renderer->template('entity/editwrapper', ['body' => $body]);
        }

        return $this->renderer->page($page, ['body' => $body, 'title' => $this->editing->formTitle($type, $post)], $status);
    }

    /**
     * Where a member goes after a delete: back to the page they came from (on this site), unless that page was the post itself (its address, its edit
     * address, its delete address), which is gone; then their drafts for a draft, else the home page.
     *
     * @param  PageContext  $page  The request's page
     * @param  list<string> $own   the post's own addresses
     * @param  bool         $draft True when the deleted post was a draft
     * @return string The address to redirect to; an empty string for the home page
     */
    private function afterDelete(PageContext $page, array $own, bool $draft): string
    {
        $referrer = (string) $page->request()->headers->get('Referer', '');
        if ($referrer !== '') {
            $path = rtrim((string) parse_url($referrer, PHP_URL_PATH), '/');
            $gone = false;
            foreach ($own as $address) {
                $mine = rtrim((string) parse_url($address, PHP_URL_PATH), '/');
                if ($mine !== '' && ($path === $mine || str_starts_with($path, $mine . '/'))) {
                    $gone = true;
                }
            }
            if (!$gone) {
                return RedirectTarget::sanitize($referrer, $this->addresses->displayUrl(), $this->addresses->configuredUrl());
            }
        }

        return $draft ? $this->addresses->displayUrl() . 'drafts/' : '';
    }
}
