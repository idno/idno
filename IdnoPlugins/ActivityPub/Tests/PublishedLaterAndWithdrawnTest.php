<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Tests;

use Tests\Queue\AsyncSiteTestCase;

/**
 * What followers are told when a post becomes public after its first save, and when a post they were sent stops being public.
 */
final class PublishedLaterAndWithdrawnTest extends AsyncSiteTestCase
{
    /** @return list<string> the types of the activities queued for delivery since the last call, in order */
    private function queuedTypes(): array
    {
        $types = [];
        foreach ($this->queuedEvents() as $event) {
            $activity = $event['data']['activity'] ?? null;
            if ($event['event'] === 'activitypub/deliver' && is_array($activity) && !in_array($event['id'], $this->seen, true)) {
                $this->seen[] = $event['id'];
                $types[] = (string) ($activity['type'] ?? '');
            }
        }

        return $types;
    }

    /** @var list<string> */
    private array $seen = [];

    /** Saves the status whose text holds $marker after running $change on it (as `$post`). */
    private function change(string $marker, string $change): void
    {
        $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true);' . "\n"
            . 'foreach (\IdnoPlugins\Status\Status::get([], [], 50) ?: [] as $post) { if (str_contains((string) $post->body, ' . $this->literal($marker) . ')) {' . "\n"
            . $change . "\n"
            . 'if (!$post->save(true)) { throw new \RuntimeException("not saved"); } return true; } }' . "\n"
            . 'throw new \RuntimeException("no such post");'
        );
    }

    /** Posts a public status as a draft, as the member with the given session cookie, through the status form. */
    private function draft(string $cookie, string $body): void
    {
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $cookie]);
        $response = $this->site()->request('POST', 'status/edit/', ['Cookie' => $cookie], $this->formToken($form->body, 'status/edit/') + ['body' => $body, 'access' => 'PUBLIC', 'publish_status' => 'draft']);
        $this->assertSame(302, $response->status, $this->serverLog());
    }

    // A post written as a draft and published later never appeared on followers' servers: they were sent an Update of a post they had never received
    public function testADraftPublishedLaterIsAnnouncedAsANewPost(): void
    {
        $cookie = $this->registerUser('alice');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $this->newSink('inbox'));

        $this->draft($cookie, 'Written first, published later');
        $this->assertSame([], $this->queuedTypes(), 'a draft is sent to nobody');

        $this->change('Written first, published later', '$post->setPublishStatus("published");');
        $this->assertSame(['Create'], $this->queuedTypes());

        $this->change('Written first, published later', '$post->body = "Written first, published later, then edited";');
        $this->assertSame(['Update'], $this->queuedTypes(), 'control: an edit of a post they have is an Update');
    }

    // A post its author made private, or took back to a draft, stayed readable on the servers that had been sent it
    public function testAPostThatStopsBeingPublicIsTakenBackFromFollowers(): void
    {
        $cookie = $this->registerUser('alice');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $this->newSink('inbox'));

        $this->publishStatus($cookie, 'Public, then private');
        $this->assertSame(['Create'], $this->queuedTypes());

        $this->change('Public, then private', '$post->setAccess($post->getOwnerID());');
        $this->assertSame(['Delete'], $this->queuedTypes(), 'made private');

        $this->change('Public, then private', '$post->body = "Public, then private, edited in private";');
        $this->assertSame([], $this->queuedTypes(), 'a private post is not spoken of again');

        $this->change('Public, then private', '$post->setAccess("PUBLIC");');
        $this->assertSame(['Create'], $this->queuedTypes(), 'made public again');

        $this->change('Public, then private', '$post->setPublishStatus("draft");');
        $this->assertSame(['Delete'], $this->queuedTypes(), 'taken back to a draft');
    }
}
