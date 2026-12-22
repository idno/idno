<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A status update stored with a reply address that is not a web address (copied from an older site) is not handed to a feed reader as the
 * item's link: a reader that links `external_url` would otherwise link `javascript:` for its subscribers.
 */
final class StoredReplyAddressInFeedTest extends PrivateSiteTestCase
{
    public function testAStoredNonWebReplyAddressIsNotInTheJsonFeed(): void
    {
        $this->registerUser('ada');
        $this->runInSite(<<<'PHP'
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A reply with a stored address that is no web address.';
        $post->inreplyto = ['javascript:alert(1)'];
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->setPublishStatus('published');
        return (bool) $post->save(true);
        PHP);

        $answer = $this->site()->request('GET', '/?_t=jsonfeed');

        $this->assertSame(200, $answer->status);
        $items = $answer->json()['items'] ?? [];
        $this->assertCount(1, $items, 'the post is in the feed');
        $this->assertArrayNotHasKey('external_url', $items[0]);
    }
}
