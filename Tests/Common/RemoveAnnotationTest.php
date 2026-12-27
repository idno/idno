<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Common\Entity;
use IdnoPlugins\Status\Status;

/**
 * An annotation is removed by the key it is stored under. Its address is another way to name it only when it names one: two annotations that share a `permalink`
 * are never told apart by it, so naming it removes neither. And two annotations of one kind made in one second with the same words are two.
 */
final class RemoveAnnotationTest extends \Tests\IdnoTestCase
{
    private ?Status $post = null;

    /** Signs in as the administrator and saves a public post to annotate. */
    public function setUp(): void
    {
        $this->swapUser($this->admin());
        $this->post = new Status();
        $this->post->body = 'A post with annotations';
        $this->post->setAccess('PUBLIC');
        $this->post->save();
    }

    /** Deletes the post. */
    public function tearDown(): void
    {
        $this->post?->delete();
        $this->post = null;
    }

    /** Makes the stored form of a remote annotation with the given words, whose permalink is always the same shared address. */
    private function annotation(string $words): array
    {
        return ['permalink' => 'https://remote.example/shared', 'owner_name' => 'A', 'owner_url' => 'https://remote.example/', 'owner_image' => '', 'content' => $words, 'time' => 1, 'title' => '', 'made_here' => false];
    }

    public function testTwoAnnotationsThatShareAPermalinkAreNotToldApartByIt(): void
    {
        $base = $this->post->getURL() . '/annotations/';
        $this->post->annotations = ['reply' => [$base . 'one' => $this->annotation('first'), $base . 'two' => $this->annotation('second')]];

        $this->assertFalse($this->post->removeAnnotation('https://remote.example/shared'), 'the address names two: it removes neither');
        $this->assertCount(2, $this->post->annotations['reply']);

        $this->assertTrue($this->post->removeAnnotation($base . 'one'), 'the key names one');
        $this->assertSame([$base . 'two'], array_keys($this->post->annotations['reply']));
    }

    public function testAnAddressThatNamesOneAnnotationStillRemovesIt(): void
    {
        $base = $this->post->getURL() . '/annotations/';
        $this->post->annotations = ['reply' => [$base . 'one' => $this->annotation('first')]];

        $this->assertTrue($this->post->removeAnnotation('https://remote.example/shared'));
        $this->assertSame([], $this->post->annotations['reply']);
    }

    public function testTwoLikesWithTheSameWordsInOneSecondAreTwoLikes(): void
    {
        $post = Entity::getByID($this->post->getID());

        $post->addAnnotation('like', 'A', 'https://example.org/a', '', '', null, null, '', [], true, true);
        $post->addAnnotation('like', 'B', 'https://example.org/b', '', '', null, null, '', [], true, true);

        $this->assertCount(2, Entity::getByID($this->post->getID())->annotations['like']);
    }

    public function testAnnotationsOfTwoKindsWithTheSameWordsInOneSecondNeverShareAKey(): void
    {
        $post = Entity::getByID($this->post->getID());

        $post->addAnnotation('like', 'A', 'https://example.org/a', '', '', null, null, '', [], true, true);
        $post->addAnnotation('share', 'B', 'https://example.org/b', '', '', null, null, '', [], true, true);

        $likeKey = array_key_first($post->annotations['like']);
        $shareKey = array_key_first($post->annotations['share']);
        $this->assertNotSame($likeKey, $shareKey, 'a key names one annotation among all the kinds: unliking must never remove a share');
        $this->assertTrue($post->removeAnnotationByKey($likeKey));
        $this->assertCount(1, $post->annotations['share']);
    }

    public function testAnnotationKeysCannotBeWorkedOutFromTheWordsAndTheTime(): void
    {
        $other = new Status();
        $other->body = 'Another post';
        $other->setAccess('PUBLIC');
        $other->save();
        try {
            $this->post->addAnnotation('like', 'A', 'https://example.org/a', '', 'same words', null, 1700000000, '', [], true, true, false, $first);
            $other->addAnnotation('like', 'A', 'https://example.org/a', '', 'same words', null, 1700000000, '', [], true, true, false, $second);

            $this->assertNotSame($first, $second, 'the same words in the same second on two posts are two different keys');
        } finally {
            $other->delete();
        }
    }

    public function testAKeyStoredBeforeKeysWereRandomIsStillFoundAndRemoved(): void
    {
        $key = md5('1700000000earlier words');
        $this->post->annotations = ['like' => [$key => $this->annotation('earlier words')]];

        $this->assertNotFalse($this->post->getAnnotation($key));
        $this->assertTrue($this->post->removeAnnotationByKey($key));
        $this->assertSame([], $this->post->annotations['like']);
    }

    public function testRemovingByKeyAndKindNeverRemovesAnAnnotationOfAnotherKind(): void
    {
        // a like and a share stored under one key (an earlier release could make that): unliking must leave the share
        $this->post->annotations = ['like' => ['dup' => $this->annotation('like')], 'share' => ['dup' => $this->annotation('share')]];

        $this->assertFalse($this->post->removeAnnotationByKey('dup'), 'a key held by two kinds names no one annotation: nothing is removed without the kind');
        $this->assertCount(1, $this->post->annotations['share']);
        $this->assertTrue($this->post->removeAnnotationByKey('dup', 'like'));
        $this->assertSame([], $this->post->annotations['like']);
        $this->assertCount(1, $this->post->annotations['share']);
        $this->assertFalse($this->post->removeAnnotationByKey('dup', 'like'), 'the like is gone, and the share is not taken in its place');
        $this->assertCount(1, $this->post->annotations['share']);
    }

    /** Catches: an author deleting their own like when an older release stored another kind under the same key, and being told it failed with nothing removed. */
    public function testAnAuthorsDeleteRemovesTheKindTheyAreTheAuthorOfWhenAKeyIsHeldByTwoKinds(): void
    {
        $mine = $this->annotation('like') + ['owner_id' => (string) $this->admin()->getID()];
        $mine['made_here'] = true;
        $this->post->annotations = ['like' => ['dup' => $mine], 'share' => ['dup' => $this->annotation('share')]];

        $this->assertTrue((new \Idno\Legacy\LegacyAnnotations())->removeAsAuthor($this->post, 'dup'));

        $fresh = Entity::getByID($this->post->getID());
        $this->assertSame([], $fresh->annotations['like']);
        $this->assertCount(1, $fresh->annotations['share'], 'the other kind stays');
    }
}
