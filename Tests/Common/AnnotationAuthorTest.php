<?php

namespace Tests\Common;

use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\Status\Status;

/**
 * A mention that arrived from elsewhere says itself who wrote it, so it is drawn with the
 * name and picture stored with it, whatever address it gives for its author. Only what was
 * made on this site is given a member's name and picture of today.
 */
class AnnotationAuthorTest extends \Tests\IdnoTestCase
{

    /// @var User
    private static $member;

    private $toDelete = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $user = new User();
        $user->handle = 'annotationauthor' . substr(md5(rand() . microtime(true)), 0, 8);
        $user->email = $user->handle . '@example.com';
        $user->setPassword(bin2hex(random_bytes(12)));
        $user->setTitle('The Member Today');
        $user->save(true);
        static::$member = $user;
    }

    public static function tearDownAfterClass(): void
    {
        if (static::$member) {
            static::$member->delete();
            static::$member = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->swapUser($this->admin());
    }

    protected function tearDown(): void
    {
        foreach ($this->toDelete as $entity) {
            $entity->delete();
        }
        $this->toDelete = [];
    }

    // A mention from another page that claims a member as its author must not be drawn as
    // that member, with the member's name and picture.
    public function testAMentionClaimingAMemberAsItsAuthorIsNotDrawnAsThatMember()
    {
        $profile = static::$member->getUUID();
        $post = $this->post();
        $post->annotations = ['reply' => [
            // As a webmention is stored
            $post->getURL() . '/annotations/' . bin2hex(random_bytes(16)) => [
                'permalink' => 'https://elsewhere.example.com/a-reply',
                'owner_name' => 'Whoever wrote it',
                'owner_url' => $profile,
                'owner_image' => 'https://elsewhere.example.com/picture.png',
                'content' => 'A reply from another site',
                'time' => time(),
                'title' => '',
                'webmention_source' => 'https://elsewhere.example.com/a-reply',
            ],
            // As one was stored before the page that sent it was recorded
            $post->getURL() . '/annotations/' . md5('earlier') => [
                'permalink' => 'https://elsewhere.example.com/an-earlier-reply',
                'owner_name' => 'Whoever wrote it',
                'owner_url' => $profile,
                'owner_image' => 'https://elsewhere.example.com/picture.png',
                'content' => 'An earlier reply from another site',
                'time' => time(),
                'title' => '',
            ],
        ]];
        $post->save();

        $replies = Status::getByID($post->getID())->getAnnotations('reply');
        $this->assertCount(2, $replies);
        foreach ($replies as $reply) {
            $this->assertSame('Whoever wrote it', $reply['owner_name']);
            $this->assertSame('https://elsewhere.example.com/picture.png', $reply['owner_image']);
        }
    }

    private function post()
    {
        $status = new Status();
        $status->body = 'annotationauthormarker' . md5(rand() . microtime(true));
        $status->setAccess('PUBLIC');
        $this->assertNotEmpty($status->save(), 'The status should have been saved.');
        $this->toDelete[] = $status;

        return $status;
    }
}
