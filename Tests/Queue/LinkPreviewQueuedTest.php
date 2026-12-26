<?php

declare(strict_types=1);

namespace Tests\Queue;

/**
 * A note published on a site whose events run on the queue reaches each follower once. What the queue stores on it a moment later from another
 * site's page, the preview of a link (`linkpreview/fetch`) or the context of the post it replies to (`replycontext/fetch`), is the site's own copy
 * and sends no `Update` of the post. (A follower's server would otherwise be told of an edit nobody made, right after the post arrived.)
 */
final class LinkPreviewQueuedTest extends AsyncSiteTestCase
{
    public function testStoringALinkPreviewSendsFollowersNoUpdate(): void
    {
        $cookie = $this->registerUser('alice');
        $inbox = $this->newSink('inbox');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $inbox);

        // The page is seeded, because the real fetch refuses loopback addresses
        $page = $this->baseUrl() . '_test/page/' . $this->newSink('page');
        $this->runInSite(
            '$u = new \Idno\Entities\UnfurledUrl(); $u->source_url = ' . $this->literal($page) . '; $u->data = ["title" => "The linked page"]; $u->setAccess("PUBLIC");'
            . ' if (!$u->save(true)) { throw new \RuntimeException("not seeded"); } return true;'
        );

        $this->publishStatus($cookie, 'Read this: ' . $page);
        // Twice: what the first run queues (an Update, if one were sent) is handled by the second
        $this->assertSame(0, $this->runWorkerOnce()['exit']);
        $this->assertSame(0, $this->runWorkerOnce()['exit']);

        $preview = $this->runInSite('return \IdnoPlugins\Status\Status::getOne(["body" => ' . $this->literal('Read this: ' . $page) . '])->link_preview;');
        $this->assertSame('The linked page', $preview['title'] ?? null, 'the preview was stored on the post');

        $requests = $this->sink($inbox);
        $this->assertCount(1, $requests, 'the follower is sent the post once');
        $this->assertStringContainsString('"type":"Create"', (string) base64_decode($requests[0]['body'], true));
        $this->assertSame([], $this->queuedEvents());
    }

    public function testStoringAReplyContextSendsFollowersNoUpdate(): void
    {
        $cookie = $this->registerUser('alice');
        $inbox = $this->newSink('inbox');
        $this->addFollower('alice', $this->baseUrl() . '_test/sink/' . $inbox);

        // A page of another site, seeded: nothing is fetched
        $target = 'https://remote.example/notes/1';
        $this->runInSite(
            '$u = new \Idno\Entities\UnfurledUrl(); $u->source_url = ' . $this->literal($target) . '; $u->data = ["title" => "A post on another site"]; $u->setAccess("PUBLIC");'
            . ' if (!$u->save(true)) { throw new \RuntimeException("not seeded"); } return true;'
        );

        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status);
        $response = $this->site()->request('POST', 'status/edit/', ['Cookie' => $cookie], $this->formToken($form->body, 'status/edit/') + [
            'body' => 'A reply to another site',
            'inreplyto' => [$target],
            'access' => 'PUBLIC',
        ]);
        $this->assertSame(302, $response->status, substr($response->body, 0, 1000));
        $this->assertSame(0, $this->runWorkerOnce()['exit']);
        $this->assertSame(0, $this->runWorkerOnce()['exit']);

        $context = $this->runInSite('return \IdnoPlugins\Status\Status::getOne(["body" => "A reply to another site"])->reply_context;');
        $this->assertSame('A post on another site', $context[$target]['title'] ?? null, 'the context was stored on the reply');

        $requests = $this->sink($inbox);
        $this->assertCount(1, $requests, 'the follower is sent the reply once');
        $this->assertStringContainsString('"type":"Create"', (string) base64_decode($requests[0]['body'], true));
    }
}
