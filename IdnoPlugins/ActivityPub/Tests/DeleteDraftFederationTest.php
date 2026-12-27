<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Tests;

use Tests\Queue\AsyncSiteTestCase;

/**
 * A draft was never sent to anyone, so deleting one must not send the followers a Delete for it; deleting a published post still does.
 */
final class DeleteDraftFederationTest extends AsyncSiteTestCase
{
    /** @return list<string> the uuids of the objects the queued deliveries delete */
    private function queuedDeletes(): array
    {
        $uuids = [];
        foreach ($this->queuedEvents() as $event) {
            $activity = $event['data']['activity'] ?? null;
            if ($event['event'] === 'activitypub/deliver' && is_array($activity) && ($activity['type'] ?? '') === 'Delete') {
                $uuids[] = (string) ($activity['object']['id'] ?? $activity['object'] ?? '');
            }
        }

        return $uuids;
    }

    /** Find the post whose body contains the given text, as stored, and give its uuid (an empty string when there is none). */
    private function uuidOf(string $body): string
    {
        return (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); foreach (\IdnoPlugins\Status\Status::get([], [], 50) ?: [] as $s) { if (str_contains((string) $s->body, ' . $this->literal($body) . ')) { return $s->getUUID(); } } return "";');
    }

    /** Delete a post by posting to its address with the logged-in member's cookie and a form token read from their settings page. */
    private function deleteThroughItsAddress(string $cookie, string $uuid): void
    {
        $form = $this->site()->request('GET', 'account/settings/', ['Cookie' => $cookie]);
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m));
        $id = substr($uuid, strrpos($uuid, '/') + 1);
        $response = $this->site()->request('POST', 'delete/' . $id, ['Cookie' => $cookie], ['__bTk' => $m[1]]);
        $this->assertContains($response->status, [200, 302], $this->serverLog());
    }

    // Followers were sent a Delete for a post they never received
    public function testAFollowerIsSentNoDeleteForAPostNeverPublished(): void
    {
        $cookie = $this->registerUser('alice');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $this->newSink('inbox'));

        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $cookie]);
        $response = $this->site()->request('POST', 'status/edit/', ['Cookie' => $cookie], $this->formToken($form->body, 'status/edit/') + ['body' => 'A draft nobody saw', 'access' => 'PUBLIC', 'publish_status' => 'draft']);
        $this->assertSame(302, $response->status, $this->serverLog());
        $draft = $this->uuidOf('A draft nobody saw');
        $this->assertNotSame('', $draft, 'the draft was saved');
        $this->publishStatus($cookie, 'A post that went out');
        $published = $this->uuidOf('A post that went out');

        $this->deleteThroughItsAddress($cookie, $draft);
        $this->assertSame([], $this->queuedDeletes(), 'nothing is sent for the draft');

        $this->deleteThroughItsAddress($cookie, $published);
        $this->assertSame([$published], $this->queuedDeletes(), 'control: the published post is taken back from the follower');
    }
}
