<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * A reply stored by a site upgraded from 1.9 is edited as the status update it is shown as. The record is saved with the new words and stays
 * a `Reply` record: stored data is never retyped by an edit. The site is not shared, because the test writes.
 */
final class StoredReplyEditTest extends PrivateSiteTestCase
{
    private const REPLY_ID = '00000000000040008000000000000b01';

    /** Catches: an edit of a stored reply being refused, or storing it again under another class than the one it was stored as. */
    public function testAStoredReplyEditedAsAStatusUpdateIsSavedAndStaysAReplyRecord(): void
    {
        $cookie = $this->registerUser('ada');
        $this->runInSite(<<<'PHP'
        $reply = new \IdnoPlugins\Status\Reply();
        $reply->_id = '00000000000040008000000000000b01';
        $reply->body = 'An answer to a post elsewhere.';
        $reply->inreplyto = ['https://example.org/post/7'];
        $reply->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $reply->setAccess('PUBLIC');
        $reply->setPublishStatus('published');
        $reply->created = (int) strtotime('2026-02-01 12:00:00 UTC');
        $reply->setSlugResilient('An answer to a post elsewhere.');
        if (!$reply->save(true)) {
            throw new \RuntimeException('not saved');
        }

        return true;
        PHP);

        $form = $this->site()->request('GET', 'status/edit/' . self::REPLY_ID, ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status, 'the edit form of the stored reply is drawn');
        $answer = $this->site()->request(
            'POST',
            'status/edit/' . self::REPLY_ID,
            ['Cookie' => $cookie, 'Referer' => $this->baseUrl()],
            self::formToken($form->body, '') + ['body' => 'An edited answer.', 'inreplyto' => ['https://example.org/post/7']]
        );
        $this->assertContains($answer->status, [200, 302], substr($answer->body, 0, 300));

        $stored = $this->runInSite('$e = \Idno\Common\Entity::getByID(\'' . self::REPLY_ID . '\'); return $e ? [get_class($e), $e->body] : null;');
        $this->assertSame([\IdnoPlugins\Status\Reply::class, 'An edited answer.'], $stored, 'saved with the new words, still a Reply record');
    }
}
