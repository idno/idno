<?php

namespace IdnoPlugins\ActivityPub\Tests;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Core\Webmention;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;

/**
 * A like, a reply, a webmention that arrives and an annotation that is deleted change the
 * post's annotations, which the post's ActivityPub object does not carry. None of them may
 * make the site deliver an Update to every follower (an anonymous webmention sender could
 * otherwise make a site deliver to all of them for each request); editing the post still does.
 *
 * Deliveries are seen as the `activitypub/deliver` events the plugin queues; the followers'
 * inboxes are on a host that does not exist.
 */
class AnnotationFederationTest extends \Tests\BrowserTestCase
{

    private static $delivered = [];
    private static $listening = false;
    private static $author;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        static::$author = static::member('apannot');
        $follower = new ActivityPubFollower();
        $follower->user_uuid = static::$author->getUUID();
        $follower->actor_uri = 'https://remote.invalid/users/reader';
        $follower->actor_inbox = 'https://remote.invalid/users/reader/inbox';
        $follower->save(true);
        static::$cleanup[] = $follower;
    }

    public function setUp(): void
    {
        if (!Idno::site()->plugins()->get('ActivityPub')) {
            $this->markTestSkipped('The ActivityPub plugin is not enabled.');
        }
        if (!static::$listening) {
            static::$listening = true;
            Idno::site()->events()->addListener(
                'activitypub/deliver', function (\Idno\Core\Event $event) {
                    static::$delivered[] = $event->data()['activity']['type'] ?? '';
                }, 100
            );
        }
    }

    /// A published post, with the deliveries it caused forgotten
    private function published()
    {
        $post = $this->post(static::$author);
        static::$delivered = [];

        return Entity::getByUUID($post->getUUID(), false);
    }

    private function mention(Entity $post, $source, $text, $status = 200)
    {
        $html = '<!doctype html><html><head><title>A page</title></head><body><div class="h-entry">'
            . '<a class="p-author h-card" href="http://203.0.113.20/mallory">Mallory</a>'
            . '<a class="u-in-reply-to" href="' . htmlspecialchars($post->getURL(), ENT_QUOTES) . '">in reply to</a>'
            . '<div class="e-content">' . htmlspecialchars($text, ENT_QUOTES) . '</div></div></body></html>';
        $old = $this->swapUser(false);
        $result = $post->addWebmentions($source, $post->getURL(), ['response' => $status, 'content' => $html], Webmention::parseContent($html, $source));
        $this->swapUser($old);

        return $result;
    }

    /**
     * Catches: every like and reply on a post sending all its followers an Update.
     */
    public function testALikeAndAReplySendNoUpdate()
    {
        $post = $this->published();
        $member = static::member('apannotfan');
        $old = $this->swapUser($member);
        $this->assertTrue($post->addAnnotation('like', $member->getTitle(), $member->getURL(), $member->getIcon(), ''));
        $this->assertTrue($post->addAnnotation('reply', $member->getTitle(), $member->getURL(), $member->getIcon(), 'A reply'));
        $this->swapUser($old);

        $this->assertSame([], static::$delivered);
        $this->assertCount(1, Entity::getByUUID($post->getUUID(), false)->getAnnotations('like'), 'The like is stored.');
    }

    /**
     * Catches: a webmention, which anyone can send, making the site deliver to every follower,
     * and the same page sending the same webmention again saving the post again.
     */
    public function testAWebmentionSendsNoUpdateAndSendingItAgainChangesNothing()
    {
        $post = $this->published();
        $source = 'http://203.0.113.20/reply-one';

        $this->assertTrue($this->mention($post, $source, 'First'));
        $this->assertSame([], static::$delivered);
        $stored = Entity::getByUUID($post->getUUID(), false);
        $this->assertCount(1, $stored->getAnnotations('reply'), 'The webmention is stored.');
        $updated = $stored->updated;

        sleep(1);
        $this->assertTrue($this->mention($stored, $source, 'First'));
        $this->assertSame($updated, Entity::getByUUID($post->getUUID(), false)->updated, 'A webmention that says what is already stored saves nothing.');

        $this->assertTrue($this->mention($stored, $source, 'First, changed'));
        $this->assertSame([], static::$delivered);
        $changed = array_values(Entity::getByUUID($post->getUUID(), false)->getAnnotations('reply'));
        $this->assertCount(1, $changed);
        $this->assertStringContainsString('changed', $changed[0]['content'], 'A changed webmention is stored.');
    }

    /**
     * Catches: a source that has gone (410), or a comment that is deleted, sending an Update.
     */
    public function testWithdrawingAWebmentionAndDeletingAnAnnotationSendNoUpdate()
    {
        $post = $this->published();
        $source = 'http://203.0.113.20/reply-two';
        $this->mention($post, $source, 'Soon gone');
        $this->mention($post, 'http://203.0.113.20/never-stored', 'x', 410);
        $this->mention(Entity::getByUUID($post->getUUID(), false), $source, '', 410);
        $this->assertSame([], static::$delivered);
        $this->assertCount(0, Entity::getByUUID($post->getUUID(), false)->getAnnotations('reply'), 'The withdrawn webmention is gone.');

        $local = $this->comment($post, static::member('apannotdel'));
        $fresh = Entity::getByUUID($post->getUUID(), false);
        $this->assertTrue($fresh->removeAnnotation($local));
        $this->assertNotEmpty($fresh->saveAnnotations());
        $this->assertSame([], static::$delivered);
        $this->assertCount(0, Entity::getByUUID($post->getUUID(), false)->getAnnotations('reply'));
    }

    /**
     * Catches: the fix silencing federation altogether: a real edit still reaches the
     * followers, even right after annotations changed.
     */
    public function testEditingThePostStillSendsAnUpdate()
    {
        $post = $this->published();
        $this->comment($post, static::member('apannotedit'));
        $this->assertSame([], static::$delivered);

        $fresh = Entity::getByUUID($post->getUUID(), false);
        $fresh->body = 'Edited ' . static::marker();
        $this->assertNotEmpty($fresh->save(true));

        $this->assertSame(['Update'], static::$delivered);
    }

    /**
     * Catches: other listeners of `updated` (search, plugins) no longer hearing about
     * annotation changes: only the ones that tell other servers about the post skip them.
     */
    public function testOtherListenersStillHearAboutAnAnnotationChange()
    {
        $post = $this->published();
        $heard = [];
        Idno::site()->events()->addListener('updated', function (\Idno\Core\Event $event) use (&$heard, $post) {
            if (($event->data()['object']->getUUID() ?? '') === $post->getUUID()) {
                $heard[] = !empty($event->data()['annotations_only']);
            }
        });

        $this->comment($post, static::member('apannotheard'));

        $this->assertSame([true], $heard);
    }
}
