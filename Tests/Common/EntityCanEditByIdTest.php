<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Entities\User;
use IdnoPlugins\Status\Status;

/**
 * Catches: `canEdit($memberId)` answering for somebody other than the member named (it answered false for every explicit id and then checked the signed-in
 * member), so an extension asking "may this member edit that post?" was told no for the owner, or yes for whoever happened to be signed in.
 */
final class EntityCanEditByIdTest extends \Tests\IdnoTestCase
{
    private ?Status $post = null;

    private ?User $other = null;

    /** Publishes a post owned by the test member and creates another member who does not own it. */
    public function setUp(): void
    {
        $this->swapUser($this->admin());
        $this->post = new Status();
        $this->post->body = 'A post owned by the test member';
        $this->post->setOwner($this->user());
        $this->post->setAccess('PUBLIC');
        $this->post->save(true);
        $this->other = new User();
        $this->other->handle = 'canedit-other';
        $this->other->email = 'canedit-other@example.com';
        $this->other->setTitle('Other');
        $this->other->save(true);
    }

    /** Deletes the post and the other member. */
    public function tearDown(): void
    {
        $this->swapUser($this->admin());
        $this->post?->delete(true);
        $this->other?->delete();
        $this->post = null;
        $this->other = null;
    }

    public function testTheOwnerNamedByIdMayEditWhoeverIsSignedIn(): void
    {
        $this->swapUser($this->other);

        $this->assertTrue($this->post->canEdit($this->user()->getID()));
        $this->assertFalse($this->post->canEdit(), 'a control: the signed-in member may not');
    }

    public function testAnotherMemberNamedByIdMayNotEvenWhenAnAdministratorIsSignedIn(): void
    {
        $this->assertFalse($this->post->canEdit($this->other->getID()));
        $this->assertTrue($this->post->canEdit(), 'a control: the signed-in administrator may');
    }

    public function testAnAdministratorNamedByIdMayEditWhoeverIsSignedIn(): void
    {
        $this->swapUser($this->user());

        $this->assertTrue($this->post->canEdit($this->admin()->getID()));
    }

    public function testAnIdThatNamesNoMemberOrIsNotTextMayNotEditEvenWhenAnAdministratorIsSignedIn(): void
    {
        foreach (['no-such-member', '0', 'https://example.com/profile/x', 12345, ['a'], true, 1.5] as $given) {
            $this->assertFalse($this->post->canEdit($given), 'refused: ' . get_debug_type($given) . ' ' . json_encode($given));
        }
    }

    public function testNoArgumentStillMeansTheSignedInMember(): void
    {
        $this->assertTrue($this->post->canEdit());
        $this->swapUser($this->other);
        $this->assertFalse($this->post->canEdit());
        $this->swapUser($this->user());
        $this->assertTrue($this->post->canEdit());
        $this->swapUser(null);
        $this->assertFalse($this->post->canEdit());
    }
}
