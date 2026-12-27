<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Http;

use Idno\Core\EventQueue;
use Idno\Entities\User;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;
use IdnoPlugins\ActivityPub\Service\Federation;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's page about federation: whether it is on, whether posts are delivered in the background (the asynchronous queue) or while members wait, and how many followers
 * each member has on other servers. It changes nothing.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    /**
     * Takes the renderer that draws the page, the federation service and the queue whose deliveries the page counts.
     */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly Federation $federation,
        private readonly EventQueue $queue,
    )
    {
    }

    /**
     * Draws the page: whether the site federates, how deliveries are made, and the number of followers of each member.
     */
    #[Route('/{lead}admin/activitypub{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Admin', settingsPage: true)]
    public function __invoke(PageContext $page): Response
    {
        $users = User::get([], [], PHP_INT_MAX);
        $members = is_array($users) ? $users : [];
        $totalFollowers = 0;
        $stats = [];
        foreach ($members as $user) {
            $count = ActivityPubFollower::getFollowerCount($user);
            $totalFollowers += $count;
            $stats[] = [
                'handle' => $user->getHandle(),
                'name' => $user->getTitle(),
                'followers' => $count,
                'has_keys' => !empty($user->publicKeyPem),
            ];
        }
        $title = 'ActivityPub Federation';

        return $this->renderer->page($page, [
            'title' => $title,
            'body' => $this->renderer->template('activitypub/admin', [
                'title' => $title,
                'total_users' => count($members),
                'total_followers' => $totalFollowers,
                'user_stats' => $stats,
                'queue_ok' => $this->queue->isAsynchronous(),
                'federation_off' => !$this->federation->federates(),
                'description' => 'ActivityPub federation allows users on this site to be followed from Mastodon and other compatible platforms.',
            ]),
        ]);
    }
}
