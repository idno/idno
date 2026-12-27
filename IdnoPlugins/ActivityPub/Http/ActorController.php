<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Http;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use IdnoPlugins\ActivityPub\ActivityBuilder;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;
use IdnoPlugins\ActivityPub\Service\Federation;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What other servers read of a member: the actor (a Person), and its outbox, followers and following collections. Every address asks
 * `Federation::refusal()` first (a private site answers none of them), then looks the member up: no such member is the site's 404 page, an account
 * that is being deleted is 410. The inboxes, which take posts, are other pages.
 *
 * They are open to a visitor of a private site only to be answered 404 there: another server has no session, and the walled garden would answer it 403.
 * They read and store nothing, so a POST, PUT or DELETE has no form token to ask for and is refused as `Federation::refusal()` says.
 */
#[AsController]
final class ActorController
{
    private const READS_ONLY = 'nothing: the address only reads, and answers a POST, PUT or DELETE as an address that is not there';

    private const ROUTE = ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+'];

    private const DEFAULTS = ['lead' => '', 'slash' => ''];

    private const METHODS = ['GET', 'HEAD', 'OPTIONS', 'POST', 'PUT', 'DELETE'];

    private const OUTBOX_PAGE = 20;

    private const FOLLOWERS_PAGE = 40;

    /** Takes the federation service that answers and refuses ActivityPub requests, and the page renderer. */
    public function __construct(
        private readonly Federation $federation,
        private readonly PageRenderer $renderer,
    )
    {
    }

    /**
     * The member's actor document (an ActivityPub `Person`), with caching and open cross-origin reads. An unknown member is the site's 404 page, a closed account is 410.
     */
    #[Route('/{lead}actor/{handle}{slash}', name: 'actor', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS, utf8: false)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Actor', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function actor(PageContext $page, string $handle): Response
    {
        return $this->ofMember($page, $handle, function (User $user) use ($page): Response {
            $page->setCaching(['Cache-Control' => 'max-age=180, public']);
            $response = $this->federation->document($page, ActivityBuilder::buildActor($user));
            $response->headers->set('Access-Control-Allow-Origin', '*');

            return $response;
        });
    }

    /**
     * The member's outbox: their public posts as Create activities, in pages of 20. Without a page number it is the collection's total and a link to the first page.
     */
    #[Route('/{lead}actor/{handle}/outbox{slash}', name: 'outbox', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS, utf8: false)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Outbox', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function outbox(PageContext $page, string $handle): Response
    {
        return $this->ofMember($page, $handle, fn (User $user): Response => $this->outboxOf($page, $user));
    }

    /** Answers for a member's outbox: the collection's total and first-page link, or one page of their Create activities. */
    private function outboxOf(PageContext $page, User $user): Response
    {
        $outboxUrl = $user->getActivityPubActorID() . '/outbox';
        $criteria = ['owner' => $user->getID(), 'publish_status' => 'published', 'access' => 'PUBLIC'];
        $number = $this->pageNumber($page);

        if ($number > 0) {
            $entities = Entity::getFromX(ActivityBuilder::NON_CONTENT_SUBTYPES, $criteria, [], self::OUTBOX_PAGE, ($number - 1) * self::OUTBOX_PAGE);
            $items = [];
            $fetched = is_array($entities) ? count($entities) : 0;
            if (is_array($entities)) {
                foreach ($entities as $entity) {
                    // only a post other servers may have: a record that is no post (a link preview) or a type that is not announced (a static page) is not listed
                    if (ActivityBuilder::isFederated($entity)) {
                        $items[] = ActivityBuilder::buildCreate($entity);
                    }
                }
            }

            // a page of fewer items is still followed by the next when the query found a full page
            return $this->federation->document($page, $this->collectionPage($outboxUrl, $number, $items, self::OUTBOX_PAGE, $fetched));
        }

        return $this->federation->document($page, [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $outboxUrl,
            'type' => 'OrderedCollection',
            'totalItems' => (int) Entity::countFromX(ActivityBuilder::NON_CONTENT_SUBTYPES, $criteria),
            'first' => $outboxUrl . '?page=1',
        ]);
    }

    /**
     * The member's followers: the addresses of their actors, in pages of 40. Without a page number it is the collection's total and a link to the first page.
     */
    #[Route('/{lead}actor/{handle}/followers{slash}', name: 'followers', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS, utf8: false)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Followers', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function followers(PageContext $page, string $handle): Response
    {
        return $this->ofMember($page, $handle, fn (User $user): Response => $this->followersOf($page, $user));
    }

    /** Answers for a member's followers: the collection's total and first-page link, or one page of their followers' actor addresses. */
    private function followersOf(PageContext $page, User $user): Response
    {
        $followersUrl = $user->getActivityPubActorID() . '/followers';
        $number = $this->pageNumber($page);

        if ($number > 0) {
            $items = [];
            foreach (ActivityPubFollower::getFollowersForUser($user, self::FOLLOWERS_PAGE, ($number - 1) * self::FOLLOWERS_PAGE) as $follower) {
                $items[] = $follower->actor_uri;
            }

            return $this->federation->document($page, $this->collectionPage($followersUrl, $number, $items, self::FOLLOWERS_PAGE));
        }

        return $this->federation->document($page, [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $followersUrl,
            'type' => 'OrderedCollection',
            'totalItems' => ActivityPubFollower::getFollowerCount($user),
            'first' => $followersUrl . '?page=1',
        ]);
    }

    /** The site follows nobody on other servers: the collection is empty. */
    #[Route('/{lead}actor/{handle}/following{slash}', name: 'following', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: self::METHODS, utf8: false)]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Following', publicOnPrivateSite: true, methods: ['GET', 'POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::READS_ONLY)]
    public function following(PageContext $page, string $handle): Response
    {
        return $this->ofMember($page, $handle, fn (User $user): Response => $this->federation->document($page, [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $user->getActivityPubActorID() . '/following',
            'type' => 'OrderedCollection',
            'totalItems' => 0,
            'orderedItems' => [],
        ]));
    }

    /** The page asked for, from 1: 0 for none or for anything that is no page number; a very large number is the last one the site will count to (an offset that fits). */
    private function pageNumber(PageContext $page): int
    {
        $text = $page->text('page');

        return preg_match('/^[0-9]{1,9}$/', $text) === 1 ? (int) $text : 0;
    }

    /**
     * One page of a collection: the page's own address, the collection it is part of, its items, and the link to the next page when this one is full
     * and to the previous one when this is not the first.
     *
     * @param string      $url     The address of the whole collection.
     * @param int         $number  The page's number, from 1.
     * @param list<mixed> $items   What the page lists.
     * @param int         $size    How many items a full page holds.
     * @param int|null    $fetched How many records the page's query returned, when some of them were left out of `$items`: the next page is decided from this
     *
     * @return array<string, mixed> The `OrderedCollectionPage` document, with `next` when the page is full and `prev` when it is not the first.
     */
    private function collectionPage(string $url, int $number, array $items, int $size, ?int $fetched = null): array
    {
        $collection = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $url . '?page=' . $number,
            'type' => 'OrderedCollectionPage',
            'partOf' => $url,
            'orderedItems' => $items,
        ];
        if (($fetched ?? count($items)) >= $size) {
            $collection['next'] = $url . '?page=' . ($number + 1);
        }
        if ($number > 1) {
            $collection['prev'] = $url . '?page=' . ($number - 1);
        }

        return $collection;
    }

    /**
     * The answer of an address of a member: the federation's refusal first, then the member's handle names no one (the site's 404 page), or an account
     * that is being deleted or a member who is banned (410: the actor is gone), else what `$answer` makes of the member.
     *
     * @param PageContext              $page   The request's page context.
     * @param string                   $handle The member's handle from the address.
     * @param \Closure(User): Response $answer Makes the response for a member who exists and whose account is open.
     */
    private function ofMember(PageContext $page, string $handle, \Closure $answer): Response
    {
        $refusal = $this->federation->refusal($page);
        if ($refusal !== null) {
            return $refusal;
        }
        $user = User::getByHandle($handle);
        if (!$user instanceof User) {
            return $this->renderer->notFound($page);
        }

        return $user->isClosed() || $user->isBanned() ? $this->renderer->gone($page) : $answer($user);
    }
}
