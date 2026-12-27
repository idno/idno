<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Tests;

use Tests\Queue\AsyncSiteTestCase;

/**
 * What other servers are told when the moderators act: a post taken down is deleted on the followers' servers and put back with a Create (a server that
 * deleted a post may not show it again), nothing is sent for a post that was never published, a banned member's actor is gone (410) with no key to verify
 * and nothing can be delivered for them but the Delete, and WebFinger no longer finds them. A site of the test's own with the asynchronous queue.
 */
final class ModerationTest extends AsyncSiteTestCase
{
    /** @return list<array{string, string}> the type and object id of each queued delivery */
    private function queuedActivities(): array
    {
        $found = [];
        foreach ($this->queuedEvents() as $event) {
            $activity = $event['data']['activity'] ?? null;
            if ($event['event'] === 'activitypub/deliver' && is_array($activity)) {
                $found[] = [(string) ($activity['type'] ?? ''), (string) ($activity['object']['id'] ?? $activity['object'] ?? '')];
            }
        }

        return $found;
    }

    /**
     * Finds the id of the stored status whose body contains the text.
     * Inside the site, ignoring access. Empty when none matches.
     */
    private function idOfPost(string $body): string
    {
        return (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); foreach (\IdnoPlugins\Status\Status::get([], [], 50) ?: [] as $s) { if (str_contains((string) $s->body, ' . $this->literal($body) . ')) { return $s->getID(); } } return "";');
    }

    /** Takes the post down (or puts it back) and tells the plugins, as a moderator's page does. */
    private function moderate(string $id, string $action): void
    {
        $this->assertTrue((bool) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $e = \Idno\Common\Entity::getByID(' . $this->literal($id) . ');'
            . ($action === 'takedown' ? ' $e->moderate();' : ' $e->unmoderate();')
            . ' $saved = $e->save(true); \Idno\Core\Idno::site()->events()->triggerEvent("moderation/' . $action . '", ["object" => $e]); return (bool) $saved;'
        ));
    }

    /**
     * Runs the queue worker once, so the queued deliveries are handled.
     */
    private function drainQueue(): void
    {
        $this->runWorkerOnce();
    }

    // Catches: a post taken down staying up on the followers' servers, or coming back with an Update (which a server that deleted it ignores) as well as the Create.
    public function testATakedownDeletesThePostOnOtherServersAndARestoreCreatesItAgain(): void
    {
        $cookie = $this->registerUser('alice');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $this->newSink('inbox'));
        $this->publishStatus($cookie, 'A post that will be moderated');
        $id = $this->idOfPost('A post that will be moderated');
        $uuid = (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \Idno\Common\Entity::getByID(' . $this->literal($id) . ')->getUUID();');
        $this->drainQueue();

        $this->moderate($id, 'takedown');
        $this->assertSame([['Delete', $uuid]], $this->queuedActivities());
        $this->drainQueue();

        $this->moderate($id, 'restore');
        $created = $this->queuedActivities();
        $this->assertSame(['Create'], array_column($created, 0), 'the restoration is announced once, with a Create and no Update of a post the servers deleted');
    }

    // Catches: the Delete of a removed post being dropped by the worker because the author was banned after the post was taken down (the order "remove this post and ban"), so the post stays up on followers' servers.
    public function testTheDeleteOfAPostTakenDownIsDeliveredAfterItsAuthorIsBanned(): void
    {
        $this->registerUser('ada');
        $cookie = $this->registerUser('alice');
        $sink = $this->newSink('inbox');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $sink);
        $this->publishStatus($cookie, 'A post removed before its author is banned');
        $id = $this->idOfPost('A post removed before its author is banned');
        $this->drainQueue();
        $this->sink($sink);

        $this->moderate($id, 'takedown');
        $this->assertTrue((bool) $this->runInSite('$by = \Idno\Entities\User::getByHandle("ada"); $u = \Idno\Entities\User::getByHandle("alice"); return $u->ban("test", $by->getID()) && $u->save(true);'));
        $this->drainQueue();

        $types = array_map(fn ($r) => (string) (json_decode((string) base64_decode((string) ($r['body'] ?? '')), true)['type'] ?? ''), $this->sink($sink));
        $this->assertSame(['Delete'], $types, 'the followers are told the post is gone');
    }

    // Catches: a banned member's post still served to other servers as ActivityPub (or an activity for it still queued for the followers), while the Delete of a post still goes out.
    public function testABannedMembersPostIsNotServedAndOnlyADeleteIsQueuedForTheFollowers(): void
    {
        $this->registerUser('ada');
        $cookie = $this->registerUser('alice');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $this->newSink('inbox'));
        $this->publishStatus($cookie, 'A post of a member who is then banned');
        $id = $this->idOfPost('A post of a member who is then banned');
        $this->drainQueue();
        $asObject = ['Accept' => 'application/activity+json'];
        $this->assertSame(200, $this->site()->request('GET', 'view/' . $id, $asObject)->status, 'control: the post is served as ActivityPub');

        $this->assertTrue((bool) $this->runInSite('$by = \Idno\Entities\User::getByHandle("ada"); $u = \Idno\Entities\User::getByHandle("alice"); return $u->ban("test", $by->getID()) && $u->save(true);'));
        $this->assertSame(406, $this->site()->request('GET', 'view/' . $id, $asObject)->status, 'a banned member\'s post is not served to other servers');

        $queue = fn (string $type) => $this->runInSite(
            '$u = \Idno\Entities\User::getByHandle("alice"); \IdnoPlugins\ActivityPub\Delivery::deliverToFollowers($u, ["type" => ' . $this->literal($type) . ', "object" => "x"]); return 1;'
        );
        $queue('Create');
        $this->assertSame([], $this->queuedActivities(), 'no Create is queued for a banned member');
        $queue('Delete');
        $this->assertSame([['Delete', 'x']], $this->queuedActivities(), 'a Delete is');
    }

    // Catches: followers sent a Delete for a draft nobody received, or a Create for one put back that was a draft, and a save of a removed post publishing it.
    public function testNothingIsSentForADraftOrForASaveOfARemovedPost(): void
    {
        $cookie = $this->registerUser('alice');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $this->newSink('inbox'));
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $cookie]);
        $this->site()->request('POST', 'status/edit/', ['Cookie' => $cookie], $this->formToken($form->body, 'status/edit/') + ['body' => 'A draft for moderation', 'access' => 'PUBLIC', 'publish_status' => 'draft']);
        $draft = $this->idOfPost('A draft for moderation');
        $this->assertNotSame('', $draft);
        $this->publishStatus($cookie, 'A post saved while removed');
        $post = $this->idOfPost('A post saved while removed');
        $this->drainQueue();

        $this->moderate($draft, 'takedown');
        $this->moderate($draft, 'restore');
        $this->assertSame([], $this->queuedActivities(), 'a draft was never sent to anyone');

        $this->moderate($post, 'takedown');
        $this->drainQueue();
        $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $e = \Idno\Common\Entity::getByID(' . $this->literal($post) . '); $e->body = "Edited while removed"; $e->save(true);');
        $this->assertSame([], $this->queuedActivities(), 'a post that is taken down is not announced by a save');
    }

    // Catches: a banned member still answering as an actor (a key to verify, an inbox that takes Follows), still found by WebFinger, or still receiving from a remote server.
    public function testABannedMembersActorIsGoneAndNothingIsDeliveredForThemButTheDelete(): void
    {
        $this->registerUser('ada');
        $this->addUser('mia');
        $sink = $this->newSink('inbox');
        $this->addFollower('mia', $this->baseUrl() . '_test/sink/' . $sink);
        $host = (string) parse_url($this->baseUrl(), PHP_URL_HOST);
        $asActor = ['Accept' => 'application/activity+json'];
        $paths = ['actor/mia', 'actor/mia/outbox', 'actor/mia/outbox?page=1', 'actor/mia/followers', 'actor/mia/following'];
        foreach ($paths as $path) {
            $this->assertSame(200, $this->site()->request('GET', $path, $asActor)->status, 'control: ' . $path);
        }
        $this->assertSame(200, $this->site()->request('GET', '.well-known/webfinger?resource=acct:mia@' . $host)->status, 'control: webfinger');

        $this->assertTrue((bool) $this->runInSite('$by = \Idno\Entities\User::getByHandle("ada"); $u = \Idno\Entities\User::getByHandle("mia"); return $u->ban("test", $by->getID()) && $u->save(true);'));

        foreach ($paths as $path) {
            $answer = $this->site()->request('GET', $path, $asActor);
            $this->assertSame(410, $answer->status, $path);
            $this->assertStringNotContainsString('publicKey', $answer->body, $path . ' has no key');
        }
        $this->assertSame(404, $this->site()->request('GET', '.well-known/webfinger?resource=acct:mia@' . $host)->status);
        foreach (['actor/mia/inbox', 'inbox'] as $path) {
            $follow = json_encode(['type' => 'Follow', 'actor' => 'https://remote.example/users/eve', 'object' => $this->baseUrl() . 'actor/mia']);
            $answer = $this->site()->request('POST', $path, ['Content-Type' => 'application/activity+json'], $follow);
            // (the shared inbox verifies the signature before it looks at who is addressed)
            $this->assertContains($answer->status, $path === 'inbox' ? [401, 404, 410] : [410], $path);
        }
        $this->assertSame([], (array) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return array_map(fn ($f) => $f->actor_uri, \IdnoPlugins\ActivityPub\Entities\ActivityPubFollower::get(["actor_uri" => "https://remote.example/users/eve"]) ?: []);'), 'nobody follows a banned member');

        $delivery = fn (string $type) => $this->runInSite(
            '$u = \Idno\Entities\User::getByHandle("mia"); return \IdnoPlugins\ActivityPub\Delivery::deliver($u, ["type" => ' . $this->literal($type) . '], ' . $this->literal($this->baseUrl() . '_test/sink/' . $sink) . ');'
        );
        $this->assertFalse($delivery('Create'), 'a Create for a banned member is refused');
        $this->assertFalse($delivery('Update'));
        $this->assertSame([], $this->sink($sink), 'the follower heard nothing');

        $this->assertTrue((bool) $this->runInSite('$u = \Idno\Entities\User::getByHandle("mia"); $u->unban(); return $u->save(true);'));
        $this->assertSame(200, $this->site()->request('GET', 'actor/mia', $asActor)->status, 'the actor is back when the ban is lifted');
        $this->assertSame(200, $this->site()->request('GET', '.well-known/webfinger?resource=acct:mia@' . $host)->status);
    }
}
