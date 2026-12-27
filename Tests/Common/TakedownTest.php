<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\Status\Status;

/**
 * A post the moderators took down: it is hidden like an unpublished one, its author cannot change it, bring it back or delete it by any route, and
 * putting it back restores exactly what it was.
 */
final class TakedownTest extends \Tests\IdnoTestCase
{
    /** @var list<Entity> */
    private array $posts = [];

    /** @var list<User> */
    private array $members = [];

    private ?User $before = null;

    /** Remembers who is signed in. */
    protected function setUp(): void
    {
        $current = Idno::site()->session()->currentUser();
        $this->before = $current instanceof User ? $current : null;
    }

    /** Deletes the posts and members the test made, and signs the earlier member back in. */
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
        $this->posts = $this->members = [];
        $this->swapUser($this->before);
    }

    /**
     * Creates a member, who is an administrator when asked, and deletes them at the end of the test.
     *
     * @param bool $admin Whether the member is an administrator.
     * @return User The saved member.
     */
    private function member(bool $admin = false): User
    {
        $user = new User();
        $user->handle = 'takedown' . bin2hex(random_bytes(4));
        $user->email = $user->handle . '@example.com';
        $user->setPassword(bin2hex(random_bytes(8)));
        $user->setTitle('Takedown');
        $user->setAdmin($admin);
        $user->save(true);
        $this->members[] = $user;

        return $user;
    }

    /**
     * Saves a new status post as the owner, to be deleted at the end of the test.
     *
     * @param User $owner The post's author.
     * @param string $access The post's access: PUBLIC, another access setting, or OWNER for the author alone.
     * @param bool $draft Whether to save it as a draft instead of publishing it.
     * @return Status The post.
     */
    private function post(User $owner, string $access = 'PUBLIC', bool $draft = false): Status
    {
        $this->swapUser($owner);
        $post = new Status();
        $post->body = 'Takedown test ' . bin2hex(random_bytes(6));
        $post->setAccess($access === 'OWNER' ? $owner->getID() : $access);
        $draft ? $post->saveAsDraft() : $post->save();
        $this->posts[] = $post;
        $this->assertNotEmpty($post->getID());

        return $post;
    }

    /**
     * Moderates the post (removes it, unless another status is given) as the member and saves it.
     *
     * @param Entity $post The post to take down.
     * @param User $by The member who does it.
     * @param string $status The moderation status to give it.
     */
    private function takeDown(Entity $post, User $by, string $status = Entity::MODERATION_REMOVED): void
    {
        $this->swapUser($by);
        $post->moderate($status);
        $this->assertNotEmpty($post->save(true));
    }

    /**
     * Loads the post again from storage, ignoring access rules.
     *
     * @param Entity $post The post whose stored copy is wanted.
     * @return Entity|null The stored post, or null when it is gone.
     */
    private function stored(Entity $post): ?Entity
    {
        Idno::site()->db()->setIgnoreAccess(true);
        $stored = Entity::getByID($post->getID());
        Idno::site()->db()->setIgnoreAccess(false);

        return $stored instanceof Entity ? $stored : null;
    }

    // Catches: a takedown that loses the status the post had, so a draft comes back published or a private post comes back public.
    public function testRestoringPutsBackExactlyTheStatusAndAccessThePostHad(): void
    {
        $admin = $this->member(true);
        $author = $this->member();
        foreach ([['PUBLIC', false, 'published'], ['OWNER', false, 'published'], ['PUBLIC', true, 'draft'], ['SITE', false, 'published']] as [$access, $draft, $status]) {
            $post = $this->post($author, $access, $draft);
            $accessBefore = $post->getAccess();
            $body = $post->body;
            $this->assertSame($status, $post->getPublishStatus());

            $this->takeDown($post, $admin);
            $this->assertTrue($this->stored($post)->isModerated());
            $this->assertSame('removed', $this->stored($post)->getPublishStatus());

            $restored = $this->stored($post);
            $restored->unmoderate();
            $this->swapUser($admin);
            $this->assertNotEmpty($restored->save(true));
            $again = $this->stored($post);
            $this->assertFalse($again->isModerated());
            $this->assertSame($status, $again->getPublishStatus(), "$access/$status");
            $this->assertEquals($accessBefore, $again->getAccess(), "$access/$status");
            $this->assertSame($body, $again->body);
            $this->assertEmpty($again->moderation_prior_status);
        }
    }

    // Catches: a second takedown (a ban's "hide everything" after a removal) overwriting the status the post had with "removed", so it can never come back.
    public function testTakingDownTwiceKeepsTheStatusFromBeforeTheFirst(): void
    {
        $post = $this->post($this->member());
        $post->moderate(Entity::MODERATION_REMOVED);
        $post->moderate(Entity::MODERATION_HIDDEN);
        $this->assertSame('hidden', $post->getModerationStatus());
        $post->unmoderate();
        $this->assertFalse($post->isModerated());
        $this->assertSame('published', $post->getPublishStatus());
        $this->assertSame('', $post->getModerationStatus());
    }

    // Catches: a status that is not a takedown (a typo, "published") being stored as one.
    public function testOnlyTheTwoStatusesAreAccepted(): void
    {
        $post = $this->post($this->member());
        $this->expectException(\InvalidArgumentException::class);
        $post->moderate('published');
    }

    // Catches: a removed post found by a visitor or another member through any finder, or readable by them; its author and an administrator still read it.
    public function testARemovedPostIsReadableByItsAuthorAndAdministratorsOnly(): void
    {
        $admin = $this->member(true);
        $author = $this->member();
        $reader = $this->member();
        $post = $this->post($author);
        $this->swapUser(null);
        $this->assertNotEmpty(Entity::getByID($post->getID()), 'control: a visitor finds the post before it is taken down');
        $this->takeDown($post, $admin);

        foreach ([null, $reader] as $viewer) {
            $this->swapUser($viewer);
            $this->assertEmpty(Entity::getByID($post->getID()));
            $this->assertEmpty(Entity::getBySlug($post->getSlug()));
            $this->assertEmpty(Status::getOne(['uuid' => $post->getUUID()]));
            $this->assertFalse($post->canRead());
        }
        foreach ([$author, $admin] as $viewer) {
            $this->swapUser($viewer);
            $this->assertNotEmpty(Entity::getByID($post->getID()));
            $this->assertTrue($post->canRead());
        }
    }

    // Catches: the author (an administrator included) editing a removed post back into view, or another member or administrator being unable to review it.
    public function testOnlyAnAdministratorWhoIsNotTheAuthorEditsARemovedPost(): void
    {
        $admin = $this->member(true);
        $adminAuthor = $this->member(true);
        $author = $this->member();
        $reader = $this->member();
        $post = $this->post($author);
        $this->assertTrue($post->canEdit(), 'control: the author edits a post that is up');
        $this->takeDown($post, $admin);

        $this->swapUser($author);
        $this->assertFalse($post->canEdit(), 'the author cannot');
        $this->assertFalse($post->canEdit($author->getID()));
        $this->swapUser($reader);
        $this->assertFalse($post->canEdit());
        $this->swapUser($admin);
        $this->assertTrue($post->canEdit(), 'an administrator who is not the author can');

        $own = $this->post($adminAuthor);
        $this->takeDown($own, $admin);
        $this->swapUser($adminAuthor);
        $this->assertFalse($own->canEdit(), 'an administrator cannot edit their own removed post');
        $this->assertFalse($own->save(), 'and cannot save it');
    }

    // Catches: a save, by an editor or by code that overrides access, publishing a taken-down post again.
    public function testASaveCannotChangeThePublishStatusOfAModeratedPost(): void
    {
        $admin = $this->member(true);
        $post = $this->post($this->member());
        $this->takeDown($post, $admin, Entity::MODERATION_HIDDEN);

        $this->swapUser($admin);
        $post->setPublishStatus('published');
        $post->save(true);
        $this->assertSame('hidden', $post->getPublishStatus());
        $this->assertSame('hidden', $this->stored($post)->getPublishStatus());
    }

    // Catches: the author deleting the evidence by a route that never asks canEdit() (an older delete route, Micropub, a plugin), while an administrator who is not the author cannot.
    public function testDeletingARemovedPostNeedsAnAdministratorWhoIsNotTheAuthor(): void
    {
        $admin = $this->member(true);
        $author = $this->member();
        $adminAuthor = $this->member(true);
        $post = $this->post($author);
        $this->takeDown($post, $admin);

        $this->swapUser($author);
        $this->assertFalse($this->stored($post)->delete());
        $this->swapUser(null);
        $this->assertFalse($this->stored($post)->delete(), 'nobody is no administrator');
        $this->assertNotNull($this->stored($post), 'the post is still there');

        $own = $this->post($adminAuthor);
        $this->takeDown($own, $admin);
        $this->swapUser($adminAuthor);
        $this->assertFalse($this->stored($own)->delete(), 'an administrator cannot delete their own removed post');

        $this->swapUser($admin);
        $this->assertNotFalse($this->stored($post)->delete(), 'control: an administrator who is not the author deletes it');
        $this->assertNull($this->stored($post));
    }

    // Catches: the removal of an account (code that sets the database to ignore access) stalling on the posts that were taken down.
    public function testTheRemovalOfAnAccountCanStillDeleteItsRemovedPosts(): void
    {
        $post = $this->post($this->member());
        $this->takeDown($post, $this->member(true));
        $this->swapUser(null);

        Idno::site()->db()->setIgnoreAccess(true);
        try {
            $this->assertNotFalse(Entity::getByID($post->getID())->delete());
        } finally {
            Idno::site()->db()->setIgnoreAccess(false);
        }
        $this->assertNull($this->stored($post));
    }

    // Catches: a comment taken off a post for a moderator being put back under another key, with other data, twice, or as something that is no comment key.
    public function testRestoreAnnotationPutsACommentBackWhereItWas(): void
    {
        $author = $this->member();
        $post = $this->post($author);
        $annotation = ['permalink' => 'https://remote.example/c', 'owner_name' => 'A', 'owner_url' => 'https://remote.example/', 'owner_image' => '', 'content' => 'A comment', 'time' => 1, 'title' => '', 'made_here' => false];
        $post->annotations = ['reply' => ['abc123' => $annotation]];
        $post->save(true);

        $key = $post->annotationKeyFor('abc123');
        $stored = $post->getAnnotation($key);
        $this->assertSame('A comment', $stored['content']);
        $this->assertTrue($post->removeAnnotation($key));
        $post->save(true);
        $this->assertFalse($this->stored($post)->getAnnotation($key));

        $post = $this->stored($post);
        $this->assertTrue($post->restoreAnnotation('reply', $key, $stored));
        $post->save(true);
        $this->assertEquals($stored, $this->stored($post)->getAnnotation($key));
        $this->assertSame('reply', $this->stored($post)->getAnnotationSubtype($key));
        $this->assertFalse($post->restoreAnnotation('reply', $key, $stored), 'a comment that is there is not put back twice');
        $this->assertFalse($post->restoreAnnotation('reply', 'javascript:alert(1)//', $stored), 'what is no comment key is not stored');
        $this->assertFalse($post->restoreAnnotation('', 'other', $stored), 'a kind is needed');
    }
}
