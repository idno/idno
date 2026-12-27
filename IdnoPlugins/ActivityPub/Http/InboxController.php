<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Http;

use Idno\Entities\User;
use Idno\Http\Page\LogText;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use IdnoPlugins\ActivityPub\ActivityHandler;
use IdnoPlugins\ActivityPub\Service\Federation;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The two inboxes: a member's (`/actor/<handle>/inbox`) and the shared one (`/inbox`), where other servers deliver activities. A GET is the
 * inbox as a collection, always empty (what was received is not shown to anyone); a POST is a delivery, handed to `ActivityHandler`, which takes it
 * on the strength of its HTTP signature alone, checked against the key the sender's actor publishes, before anything is stored or sent.
 *
 * Every action asks `Federation::refusal()` first: a private site has no inboxes, whatever the method. They are open to a visitor of a private site
 * only to be answered so: another server has no session, and the walled garden would answer it 403. A delivery has no form token: it is made
 * stateless before the action runs, so it never acts as a signed-in browser's member and leaves that browser's session alone.
 */
#[AsController]
final class InboxController
{
    private const SIGNED = 'the HTTP signature of the sending server, verified against its actor\'s published key before anything is stored';

    private const ROUTE = ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+'];

    private const DEFAULTS = ['lead' => '', 'slash' => ''];

    private const SHARED_ROUTE = ['lead' => '/?', 'slash' => '/?'];

    /** The shared inbox is the inbox of no one member. */
    private const SHARED = ['lead' => '', 'slash' => '', 'handle' => ''];

    /**
     * Builds the inbox with the federation service, the renderer of its answers, the site's addresses and the logger.
     */
    public function __construct(
        private readonly Federation $federation,
        private readonly PageRenderer $renderer,
        private readonly SiteAddresses $addresses,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * An inbox read as a collection. It is always empty, because what was received is not shown to anyone. `$handle` is empty for the shared inbox.
     */
    #[Route('/{lead}actor/{handle}/inbox{slash}', name: 'inbox', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[Route('/{lead}inbox{slash}', name: 'shared_inbox', requirements: self::SHARED_ROUTE, defaults: self::SHARED, methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Inbox', publicOnPrivateSite: true)]
    public function collection(PageContext $page, string $handle): Response
    {
        $refusal = $this->federation->refusal($page);
        if ($refusal !== null) {
            return $refusal;
        }

        if ($handle === '') {
            $id = $this->addresses->displayUrl() . 'inbox';
        } else {
            $user = User::getByHandle($handle);
            if (!$user instanceof User) {
                return $this->renderer->notFound($page);
            }
            if ($user->isClosed() || $user->isBanned()) {
                // The account is being deleted, or the member is banned: the actor is gone
                return $this->renderer->gone($page);
            }
            $id = $user->getActivityPubActorID() . '/inbox';
        }

        // An inbox must be an OrderedCollection; what it received is not shown
        return $this->federation->document($page, [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $id,
            'type' => 'OrderedCollection',
            'totalItems' => 0,
            'orderedItems' => [],
        ]);
    }

    /**
     * A delivery. The member named in a member's inbox address is looked up here only to refuse a banned member's inbox (410, as its GET): the activity
     * names whom it is for, and `ActivityHandler` compares the two only once the signature is verified. Before that it looks up only the member the activity's object names, by handle and
     * only for an address under the site's `actor/`, to sign the fetch of the sender's key.
     * A PUT or DELETE is the site's 404 page (or the private site's 404, as for every federation address).
     */
    #[Route('/{lead}actor/{handle}/inbox{slash}', name: 'inbox_receive', requirements: self::ROUTE, defaults: self::DEFAULTS, methods: ['POST', 'PUT', 'DELETE', 'OPTIONS'], utf8: false)]
    #[Route('/{lead}inbox{slash}', name: 'shared_inbox_receive', requirements: self::SHARED_ROUTE, defaults: self::SHARED, methods: ['POST', 'PUT', 'DELETE', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Inbox', publicOnPrivateSite: true, methods: ['POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::SIGNED)]
    public function receive(PageContext $page, string $handle): Response
    {
        $refusal = $this->federation->refusal($page, ['POST']);
        if ($refusal !== null) {
            return $refusal;
        }

        // A banned or closed member has no actor and takes no delivery: other servers are told it is gone (nothing else is looked up before the signature is)
        if ($handle !== '') {
            $member = User::getByHandle($handle);
            if ($member instanceof User && ($member->isBanned() || $member->isClosed())) {
                return $this->renderer->gone($page);
            }
        }

        $request = $page->request();
        $inbox = $handle === '' ? 'ActivityPub SharedInbox' : 'ActivityPub Inbox';
        $for = $handle === '' ? '' : ' for handle=' . LogText::clean($handle);
        try {
            // The body is read once, from the request, and never logged
            $this->logger->info(
                $inbox . ': POST' . $for
                . ' body_length=' . strlen($request->getContent())
                . ' from=' . LogText::clean((string) ($request->getClientIp() ?? 'unknown'))
                . ' content_type=' . LogText::clean((string) ($request->headers->get('Content-Type') ?? 'none'))
            );

            $result = ActivityHandler::handle($request, $handle === '' ? null : $handle);

            $this->logger->info($inbox . ': Response status=' . $result['status'] . $for);

            return $this->federation->answer($page, (int) $result['status'], (string) $result['body'], 'application/json');
        } catch (\Throwable $e) {
            $this->logger->error($inbox . ': Uncaught error: ' . LogText::clean($e->getMessage()) . ' in ' . $e->getFile() . ':' . $e->getLine());

            return $this->federation->answer($page, 500, (string) json_encode(['error' => 'Internal server error']), 'application/json');
        }
    }
}
