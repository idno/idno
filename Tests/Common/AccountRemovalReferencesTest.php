<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Common\Entity;
use Idno\Entities\AccessGroup;
use Idno\Entities\Invitation;
use Idno\Entities\User;
use Idno\Storage\RecordStore;
use IdnoPlugins\Status\Status;

/**
 * Removing a member's account removes what points at the member and belongs to nobody else: the entries in other members' lists of people they follow,
 * the member's place in other members' access groups, and the invitations the member sent. It never deletes or changes another member's posts, and never
 * touches the follows between two other members.
 */
final class AccountRemovalReferencesTest extends \Tests\IdnoTestCase
{
    /** @var list<Entity> */
    private array $made = [];

    public function setUp(): void
    {
        $this->swapUser($this->admin());
    }

    public function tearDown(): void
    {
        $this->swapUser($this->admin());
        foreach (array_reverse($this->made) as $entity) {
            $fresh = Entity::getByID((string) $entity->getID());
            if ($fresh instanceof Entity) {
                $fresh->delete();
            }
        }
        $this->made = [];
    }

    private function member(string $name): User
    {
        $member = new User();
        $member->handle = $name . substr(bin2hex(random_bytes(4)), 0, 8);
        $member->email = $member->handle . '@example.com';
        $member->setTitle(ucfirst($name));
        $this->assertNotFalse($member->save(true));
        $this->made[] = $member;

        return $member;
    }

    private function reload(Entity $entity): ?Entity
    {
        $found = Entity::getByID((string) $entity->getID());

        return $found instanceof Entity ? $found : null;
    }

    private function follow(User $who, User $whom): void
    {
        $who = $this->reload($who);
        $whom = $this->reload($whom);
        $this->swapUser($who); // the group of the people someone follows is made as the member who follows
        $this->assertTrue($who->addFollowing($whom));
        $this->assertNotFalse($who->save(true));
        $this->swapUser($this->admin());
    }

    /** @return list<string> */
    private function following(User $who): array
    {
        return array_keys($this->reload($who)->getFollowingArray());
    }

    private function remove(User $member): void
    {
        $this->assertSame('removed', $this->reload($member)->removeAccount());
    }

    /** Catches: a removed member staying in the people other members follow (a dead entry in their list) while the follows between others are lost. */
    public function testRemovedMemberLeavesOtherMembersFollowListsAndNoOtherFollowIsTouched(): void
    {
        $mia = $this->member('mia');
        $max = $this->member('max');
        $bea = $this->member('bea');
        $this->follow($max, $mia);
        $this->follow($max, $bea);
        $this->follow($bea, $mia);
        $this->follow($bea, $max);
        $this->follow($mia, $max);

        $this->remove($mia);

        $this->assertSame([(string) $bea->getID()], $this->following($max), 'Max still follows Bea and no longer lists Mia');
        $this->assertSame([(string) $max->getID()], $this->following($bea), 'Bea still follows Max and no longer lists Mia');
        $group = AccessGroup::getOne(['owner' => $max->getID(), 'access_group_type' => 'FOLLOWING']);
        $this->assertNotFalse($group);
        $this->assertFalse($group->isMember($mia->getID()), 'the group of the people Max follows no longer names Mia');
        $this->assertTrue($group->isMember($bea->getID()));
    }

    /** Catches: a removed member keeping read, write or admin rights in a group another member made, which stays (and keeps its other members). */
    public function testRemovedMemberLeavesTheAccessGroupsOfOthersAndTheGroupStays(): void
    {
        $mia = $this->member('mia');
        $max = $this->member('max');
        $bea = $this->member('bea');
        $this->swapUser($this->reload($max));
        $group = new AccessGroup();
        $group->title = 'Friends';
        $this->assertNotFalse($group->save(true));
        $this->made[] = $group;
        foreach (['read', 'write', 'admin'] as $right) {
            $this->assertTrue($group->addMember($mia->getID(), $right));
            $this->assertTrue($group->addMember($bea->getID(), $right));
        }
        $this->assertNotFalse($group->save(true));
        $this->swapUser($this->admin());

        $this->remove($mia);

        $kept = $this->reload($group);
        $this->assertNotNull($kept, 'the group is Max\'s and stays');
        $this->assertSame($max->getID(), $kept->getOwnerID());
        foreach (['read', 'write', 'admin'] as $right) {
            $this->assertFalse($kept->isMember($mia->getID(), $right), "Mia is not in $right");
            $this->assertTrue($kept->isMember($bea->getID(), $right), "Bea still is in $right");
        }
    }

    /** Catches: an invitation a removed member sent staying valid with nobody to answer for it, while another member's invitation is left alone. */
    public function testInvitationsTheMemberSentGoAndOthersStay(): void
    {
        $mia = $this->member('mia');
        $max = $this->member('max');
        $make = function (User $by, string $email): Invitation {
            $invitation = new Invitation();
            $invitation->associateWithEmail($email);
            $invitation->invited_by = $by->getID();
            $invitation->setOwner($by);
            $this->assertNotFalse($invitation->save(true));
            $this->made[] = $invitation;

            return $invitation;
        };
        $mine = $make($mia, 'one@example.com');
        $other = $make($max, 'two@example.com');

        $this->remove($mia);

        $this->assertNull($this->reload($mine));
        $this->assertNotNull($this->reload($other));
    }

    /**
     * Catches: removing a member deleting or changing another member's post: a post that carries the removed member's like and reply is not touched
     * (the annotations stay on it, with the name they were made under).
     */
    public function testAnotherMembersPostSurvivesUnchangedWithTheRemovedMembersLikeAndReply(): void
    {
        $mia = $this->member('mia');
        $max = $this->member('max');
        $post = new Status();
        $post->body = 'Max writes';
        $post->setOwner($max);
        $post->setAccess('PUBLIC');
        $this->assertNotFalse($post->save(true));
        $this->made[] = $post;
        $miaId = (string) $mia->getID();
        $reloaded = $this->reload($post);
        $reloaded->addAnnotation('like', 'Mia', $mia->getURL(), '', '', null, null, '', ['owner_id' => $miaId], false, true);
        $reloaded->addAnnotation('reply', 'Mia', $mia->getURL(), '', 'Hello', null, null, '', ['owner_id' => $miaId], false, true);
        $before = \Idno\Core\Idno::container()->get(RecordStore::class)->findById('entities', (string) $post->getID());

        $this->remove($mia);

        $after = \Idno\Core\Idno::container()->get(RecordStore::class)->findById('entities', (string) $post->getID());
        $this->assertSame($before, $after, 'the post record is as it was, byte for byte');
        $this->assertCount(1, $this->reload($post)->annotations['like']);
        $this->assertCount(1, $this->reload($post)->annotations['reply']);
    }

    /**
     * Catches: a follower being skipped when the clean-up of follow lists goes on in small pages and a member is removed between two of them (a dead entry
     * for the removed account stays in that member's list).
     */
    public function testNoFollowerIsSkippedWhenTheCleanUpPagesAndAMemberIsRemovedBetweenPages(): void
    {
        $mia = $this->member('mia');
        $followers = [];
        for ($i = 0; $i < 6; $i++) {
            $followers[$i] = $this->member('f' . $i);
            $this->follow($followers[$i], $mia);
        }
        $miaId = (string) $mia->getID();

        $cursor = User::forgetFromFollowLists($miaId, 2, 0.0, null);
        $this->assertNotNull($cursor, 'a control: the first page of two is not all of them');
        $this->reload($followers[3])->delete(); // a member goes between two pages
        $guard = 0;
        while ($cursor !== null && $guard++ < 10) {
            $cursor = User::forgetFromFollowLists($miaId, 2, 0.0, $cursor);
        }

        $this->assertNull($cursor);
        foreach ($followers as $i => $follower) {
            if ($i !== 3) {
                $this->assertNotContains($miaId, $this->following($follower), "follower $i no longer lists the removed member");
            }
        }
    }

    /** Catches: a page of the follow-list clean-up that cannot be saved being dropped without a word, so that the account goes and a dead entry stays unnoticed. */
    public function testAFollowListThatCannotBeSavedMakesTheCleanUpFailSoItIsRetried(): void
    {
        $mia = $this->member('mia');
        $max = $this->member('max');
        $this->follow($max, $mia);
        $refuse = true;
        \Idno\Core\Idno::site()->events()->addListener('save', function (\Idno\Core\Event $event) use ($max, &$refuse) {
            $object = $event->data()['object'] ?? null;
            if ($refuse && $object instanceof User && $object->getID() === $max->getID()) {
                $event->setResponse(false);
            }
        });
        try {
            $failed = false;
            try {
                User::forgetFromFollowLists((string) $mia->getID(), 10, 60.0, null);
            } catch (\RuntimeException $e) {
                $failed = true;
            }
            $this->assertTrue($failed, 'the failure is raised, so the queue tries again');
        } finally {
            $refuse = false;
        }
        $this->assertNull(User::forgetFromFollowLists((string) $mia->getID(), 10, 60.0, null), 'run again, it finishes');
        $this->assertNotContains((string) $mia->getID(), $this->following($max));
    }
}
