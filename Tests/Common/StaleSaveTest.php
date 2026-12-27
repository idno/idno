<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\Status\Status;

/**
 * A copy of a member or a post that was read before an administrator banned the member or took the post down is saved afterwards (a slow request that
 * was in flight): what the administrator did stays done, and the ban and the takedown can still be lifted by the code that made them.
 */
final class StaleSaveTest extends \Tests\IdnoTestCase
{
    /** @var list<User> */
    private array $members = [];

    /** @var list<Entity> */
    private array $posts = [];

    private ?User $before = null;

    /**
     * Remembers the user who is logged on, to put back afterwards.
     */
    protected function setUp(): void
    {
        $current = Idno::site()->session()->currentUser();
        $this->before = $current instanceof User ? $current : null;
    }

    /**
     * Deletes the posts and members the test made and logs the earlier user back on.
     */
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
     * Saves a new member with a random handle and keeps it for removal.
     *
     * @param bool $admin Whether the member is an administrator
     */
    private function member(bool $admin = false): User
    {
        $user = new User();
        $user->handle = 'stale' . bin2hex(random_bytes(4));
        $user->email = $user->handle . '@example.com';
        $user->setPassword(bin2hex(random_bytes(8)));
        $user->setTitle('Stale');
        $user->setAdmin($admin);
        $user->save(true);
        $this->members[] = $user;

        return $user;
    }

    /**
     * Reads a fresh copy of a member from storage.
     */
    private function load(User $user): User
    {
        $copy = User::getByID((string) $user->getID());
        $this->assertInstanceOf(User::class, $copy);

        return $copy;
    }

    // Catches: a member's slow request saving its old copy over a ban, so the ban is gone and the administrator right is back, with nobody told.
    public function testAMemberLoadedBeforeABanDoesNotLiftTheBanWhenSaved(): void
    {
        $boss = $this->member(true);
        $other = $this->member(true);
        $stale = $this->load($other);
        $this->assertTrue($this->load($other)->isAdmin());

        $fresh = $this->load($other);
        $this->assertTrue($fresh->ban('spam', (string) $boss->getID()));
        $fresh->save(true);

        $stale->setTitle('Changed while banned');
        $stale->save(true);

        $stored = $this->load($other);
        $this->assertTrue($stored->isBanned());
        $this->assertSame('spam', $stored->ban_reason);
        $this->assertFalse($stored->isAdmin());
        $this->assertSame('Changed while banned', $stored->getTitle(), 'the rest of the stale copy is still saved');
    }

    // Catches: a ban that cannot be lifted any more once the stale-save protection exists.
    public function testALiftedBanStaysLiftedAndSavesNormally(): void
    {
        $boss = $this->member(true);
        $member = $this->member();
        $banned = $this->load($member);
        $banned->ban('x', (string) $boss->getID());
        $banned->save(true);

        $lift = $this->load($member);
        $lift->unban();
        $lift->save(true);
        $this->assertFalse($this->load($member)->isBanned());

        $again = $this->load($member);
        $again->setTitle('After');
        $again->save(true);
        $this->assertFalse($this->load($member)->isBanned());
    }

    /**
     * Logs the owner on and saves a new status update by them, keeping it for removal.
     *
     * @param User $owner The member who writes the post
     */
    private function post(User $owner): Status
    {
        $this->swapUser($owner);
        $post = new Status();
        $post->body = 'Stale save ' . bin2hex(random_bytes(6));
        $post->save();
        $this->posts[] = $post;

        return $post;
    }

    /**
     * Reads a post from storage with access checks off, so a taken-down post is found too.
     */
    private function storedPost(Entity $post): Entity
    {
        Idno::site()->db()->setIgnoreAccess(true);
        $stored = Entity::getByID($post->getID());
        Idno::site()->db()->setIgnoreAccess(false);
        $this->assertInstanceOf(Entity::class, $stored);

        return $stored;
    }

    // Catches: an owner's edit, begun before a takedown, publishing the post again on the site, the fediverse and Bluesky.
    public function testAPostLoadedBeforeATakedownStaysTakenDownWhenItsOwnerSavesIt(): void
    {
        $admin = $this->member(true);
        $owner = $this->member();
        $post = $this->post($owner);
        $stale = $this->storedPost($post);

        $this->swapUser($admin);
        $taken = $this->storedPost($post);
        $taken->moderate();
        $this->assertNotEmpty($taken->save(true));

        $this->swapUser($owner);
        $stale->body = 'edited by the owner';
        $this->assertFalse($stale->save(), 'the owner is refused: the stored post is taken down');
        $stale->save(true);

        $stored = $this->storedPost($post);
        $this->assertTrue($stored->isModerated());
        $this->assertSame('removed', $stored->getPublishStatus());
    }

    // Catches: code that saves a stale copy with access override (a sync, a background job) writing the takedown away.
    public function testAStaleCopySavedByCodeKeepsTheTakedown(): void
    {
        $admin = $this->member(true);
        $post = $this->post($this->member());
        $stale = $this->storedPost($post);

        $this->swapUser($admin);
        $taken = $this->storedPost($post);
        $taken->moderate(Entity::MODERATION_HIDDEN);
        $taken->save(true);

        $stale->some_note = 'added by a background job';
        $stale->save(true);

        $stored = $this->storedPost($post);
        $this->assertSame('hidden', $stored->getModerationStatus());
        $this->assertSame('hidden', $stored->getPublishStatus());
        $this->assertSame('added by a background job', $stored->some_note);
    }

    // Catches: a restore that stops working once the stale-save protection exists (restoring is the other half of a takedown).
    public function testARestoredPostIsPublishedAgainAndAStaleTakenDownCopyDoesNotTakeItDownAgain(): void
    {
        $admin = $this->member(true);
        $post = $this->post($this->member());
        $this->swapUser($admin);
        $taken = $this->storedPost($post);
        $taken->moderate();
        $taken->save(true);
        $staleTakenDown = $this->storedPost($post);

        $restored = $this->storedPost($post);
        $restored->unmoderate();
        $restored->save(true);
        $this->assertFalse($this->storedPost($post)->isModerated());
        $this->assertSame('published', $this->storedPost($post)->getPublishStatus());

        $staleTakenDown->save(true);
        $stored = $this->storedPost($post);
        $this->assertFalse($stored->isModerated());
        $this->assertSame('published', $stored->getPublishStatus());
    }
}
