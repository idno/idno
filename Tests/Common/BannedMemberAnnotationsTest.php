<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\Status\Status;

/**
 * A member who is banned together with everything they posted also vanishes from the comments and likes they left on other people's posts, for
 * everybody but administrators, and comes back with them when the ban is lifted.
 */
final class BannedMemberAnnotationsTest extends \Tests\IdnoTestCase
{
    /** @var list<User> */
    private array $members = [];

    /** @var list<Entity> */
    private array $posts = [];

    private ?User $before = null;

    /** Remembers the signed-in member, so tearDown can put them back. */
    protected function setUp(): void
    {
        $current = Idno::site()->session()->currentUser();
        $this->before = $current instanceof User ? $current : null;
    }

    /** Signs the administrator in to delete what the test made, then restores the member who was signed in. */
    protected function tearDown(): void
    {
        $this->swapUser($this->admin());
        Idno::site()->db()->setIgnoreAccess(true);
        foreach ($this->posts as $post) {
            $post->delete();
        }
        Idno::site()->db()->setIgnoreAccess(false);
        foreach ($this->members as $member) {
            $member->delete();
        }
        $this->members = $this->posts = [];
        $this->swapUser($this->before);
    }

    /**
     * Makes and saves a member with a random handle.
     *
     * @param bool $admin Whether the member is an administrator.
     */
    private function member(bool $admin = false): User
    {
        $user = new User();
        $user->handle = 'annot' . bin2hex(random_bytes(4));
        $user->email = $user->handle . '@example.com';
        $user->setPassword(bin2hex(random_bytes(8)));
        $user->setTitle('Annotator');
        $user->setAdmin($admin);
        $user->save(true);
        $this->members[] = $user;

        return $user;
    }

    /**
     * Loads the stored copy of a post, with access checks off.
     *
     * @param Entity $post The post to load.
     */
    private function stored(Entity $post): Entity
    {
        Idno::site()->db()->setIgnoreAccess(true);
        $stored = Entity::getByID($post->getID());
        Idno::site()->db()->setIgnoreAccess(false);
        $this->assertInstanceOf(Entity::class, $stored);

        return $stored;
    }

    // Catches: a banned member's comment and like staying on other people's posts, in the page and in the post's JSON, while the member and their posts are hidden.
    public function testABannedMembersCommentsAndLikesAreNotShownAndComeBackWhenTheBanIsLifted(): void
    {
        $admin = $this->member(true);
        $author = $this->member();
        $commenter = $this->member();
        $this->swapUser($author);
        $post = new Status();
        $post->body = 'A post with comments ' . bin2hex(random_bytes(4));
        $post->save();
        $this->posts[] = $post;

        $this->swapUser($commenter);
        $stored = $this->stored($post);
        $stored->addAnnotation('reply', 'Annotator', $commenter->getURL(), '', 'A comment by the member', null, null, '', ['owner_id' => (string) $commenter->getID()], false, true);
        $stored->addAnnotation('like', 'Annotator', $commenter->getURL(), '', '', null, null, '', ['owner_id' => (string) $commenter->getID()], false, true);
        $stored->addAnnotation('reply', 'A remote person', 'https://remote.example/', '', 'A comment from elsewhere', 'https://remote.example/c/1', null, '', [], false, false);
        $stored->save(true);

        $this->swapUser(null);
        $visitor = $this->stored($post);
        $this->assertCount(2, $visitor->getAnnotations('reply'), 'control: both comments are shown before the ban');
        $this->assertSame(1, $visitor->countAnnotations('like'));

        $this->swapUser($admin);
        $member = User::getByID((string) $commenter->getID());
        $this->assertTrue($member->ban('abuse', (string) $admin->getID(), true));
        $member->save(true);

        $this->swapUser(null);
        $visitor = $this->stored($post);
        $replies = $visitor->getAnnotations('reply');
        $this->assertCount(1, $replies, 'only the comment from elsewhere is left');
        $this->assertStringContainsString('from elsewhere', json_encode($replies));
        $this->assertSame(0, $visitor->countAnnotations('like'));
        $this->assertSame([], $visitor->getAnnotations('like'));
        $this->assertStringNotContainsString('A comment by the member', json_encode($visitor->jsonSerialize()));
        $this->assertStringNotContainsString('A comment by the member', json_encode($visitor->getAllAnnotations()));

        $this->swapUser($admin);
        $this->assertCount(2, $this->stored($post)->getAnnotations('reply'), 'an administrator still sees it');

        $member = User::getByID((string) $commenter->getID());
        $member->unban();
        $member->save(true);
        $this->swapUser(null);
        $visitor = $this->stored($post);
        $this->assertCount(2, $visitor->getAnnotations('reply'), 'back with the member');
        $this->assertSame(1, $visitor->countAnnotations('like'));
    }

    // Catches: a ban that does not hide the profile (no "hide everything") taking the member's comments away anyway.
    public function testABanThatKeepsTheProfileKeepsTheComments(): void
    {
        $admin = $this->member(true);
        $author = $this->member();
        $commenter = $this->member();
        $this->swapUser($author);
        $post = new Status();
        $post->body = 'Another post ' . bin2hex(random_bytes(4));
        $post->save();
        $this->posts[] = $post;
        $stored = $this->stored($post);
        $stored->addAnnotation('reply', 'Annotator', $commenter->getURL(), '', 'Stays', null, null, '', ['owner_id' => (string) $commenter->getID()], false, true);
        $stored->save(true);

        $member = User::getByID((string) $commenter->getID());
        $this->assertTrue($member->ban('x', (string) $admin->getID(), false));
        $member->save(true);

        $this->swapUser(null);
        $this->assertSame(1, $this->stored($post)->countAnnotations('reply'));
    }
}
