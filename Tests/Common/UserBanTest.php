<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Core\Idno;
use Idno\Entities\User;
use IdnoPlugins\Status\Status;

/**
 * Who may ban a member, what a ban records and what it ends. Every rule is held by the methods that change the member, so a page, a plugin or a
 * console command that calls them cannot skip one.
 */
final class UserBanTest extends \Tests\IdnoTestCase
{
    /** @var list<User> */
    private array $made = [];

    private ?User $before = null;

    /** Remembers who was logged in, to put them back afterwards. */
    protected function setUp(): void
    {
        $current = Idno::site()->session()->currentUser();
        $this->before = $current instanceof User ? $current : null;
    }

    /** Deletes the members the test made, as an administrator, and logs the earlier user back on. */
    protected function tearDown(): void
    {
        $this->swapUser($this->admin());
        foreach ($this->made as $user) {
            $user->delete();
        }
        $this->made = [];
        $this->swapUser($this->before);
    }

    /** Saves a new member whose handle starts with the given one (made unique), an administrator if asked, and removes it after the test. */
    private function member(string $handle, bool $admin = false): User
    {
        $user = new User();
        $user->handle = $handle . bin2hex(random_bytes(4));
        $user->email = $user->handle . '@example.com';
        $user->setPassword(bin2hex(random_bytes(8)));
        $user->setTitle(ucfirst($handle));
        $user->setAdmin($admin);
        $user->save(true);
        $this->made[] = $user;

        return $user;
    }

    /** The member as it is stored now, read again from the database. */
    private function fresh(User $user): User
    {
        $stored = User::getByID((string) $user->getID());
        $this->assertInstanceOf(User::class, $stored);

        return $stored;
    }

    // Catches: a ban that forgets who made it, why and when, or a lifted ban that leaves any of it behind (the id is what the 1.9 data holds too).
    public function testABanRecordsWhoWhenAndWhyByRecordIdAndLiftingItClearsAll(): void
    {
        $admin = $this->member('banadmin', true);
        $member = $this->member('banmember');
        $this->assertNull($member->getBan());

        $this->assertTrue($member->ban('Threats against another member', $admin->getID()));
        $member->save(true);

        $ban = $this->fresh($member)->getBan();
        $this->assertSame('Threats against another member', $ban['reason']);
        $this->assertSame($admin->getID(), $ban['by'], 'the administrator is named by record id');
        $this->assertEqualsWithDelta(time(), $ban['time'], 5);
        $this->assertTrue($this->fresh($member)->isBanned());

        $stored = $this->fresh($member);
        $stored->unban();
        $stored->save(true);
        $this->assertFalse($this->fresh($member)->isBanned());
        $this->assertNull($this->fresh($member)->getBan());
        $this->assertFalse($this->fresh($member)->isHiddenByBan());
    }

    // Catches: a member banning another member, or a banned or deleted administrator, or somebody who is no member at all, because a page forgot to ask.
    public function testOnlyAnAdministratorWhoCanActBansAMember(): void
    {
        $member = $this->member('banmember');
        $other = $this->member('banother');
        $this->assertFalse($member->ban('r', $other->getID()), 'a member who is not an administrator cannot ban');
        $this->assertFalse($member->ban('r', ''), 'nobody is no administrator');
        $this->assertFalse($member->ban('r', 'no-such-record'), 'a record that is no member is no administrator');
        $this->assertFalse($member->canBeBannedBy((string) $member->getID()));
        $this->assertFalse($member->isBanned(), 'nothing changed');

        $banned = $this->member('banadmin', true);
        $actor = $this->member('banactor', true);
        $this->assertTrue($banned->ban('r', $actor->getID()));
        $banned->save(true);
        $this->assertFalse($member->ban('r', $banned->getID()), 'a banned administrator cannot ban');

        $closed = $this->member('banclosed', true);
        $closed->account_closed = time();
        $closed->save(true);
        $this->assertFalse($member->ban('r', $closed->getID()), 'an administrator whose account is being deleted cannot ban');

        $this->assertTrue($member->ban('r', $actor->getID()), 'control: an administrator who can act bans');
    }

    // Catches: an administrator banning themselves, which would end their own access.
    public function testNobodyBansThemselvesAdministratorsIncluded(): void
    {
        $admin = $this->member('banadmin', true);
        $this->member('banadmin', true);

        $this->assertFalse($admin->ban('r', $admin->getID()));
        $this->assertFalse($admin->isBanned());
        $this->assertTrue($admin->admin, 'the right is untouched');
    }

    // Catches: a banned administrator keeping the right, or getting it back when the ban is lifted (a lifted ban restores access to the site, not authority over it).
    public function testBanningAnAdministratorTakesTheRightForGoodAndTheyAreNoLongerCounted(): void
    {
        $acting = $this->member('banadmin', true);
        $other = $this->member('banadmin', true);
        $before = User::countUnbannedAdmins();

        $this->assertTrue($other->ban('r', $acting->getID()));
        $other->save(true);
        $this->assertEmpty($this->fresh($other)->admin);
        $this->assertSame($before - 1, User::countUnbannedAdmins());

        $stored = $this->fresh($other);
        $stored->unban();
        $stored->save(true);
        $this->assertEmpty($this->fresh($other)->admin, 'lifting a ban does not give the right back');
    }

    // Catches: a banned member being logged on, kept signed in, or allowed to change a post of theirs by a request that was already authorised.
    public function testABannedMemberCannotBeLoggedOnOrEditAnything(): void
    {
        $admin = $this->member('banadmin', true);
        $member = $this->member('banmember');

        $this->swapUser($member);
        $post = new Status();
        $post->body = 'Before the ban ' . bin2hex(random_bytes(4));
        $post->setAccess('PUBLIC');
        $this->assertNotEmpty($post->save());
        $this->assertTrue($post->canEdit(), 'control: a member edits their own post');

        $this->swapUser(null);
        $member->ban('r', $admin->getID());
        $member->save(true);
        $stored = $this->fresh($member);

        $this->assertFalse(Idno::site()->session()->logUserOn($stored));
        $this->assertFalse(Idno::site()->session()->isLoggedOn());
        $this->assertFalse(Idno::site()->session()->refreshSessionUser($stored));
        $this->assertFalse($post->canEdit($member->getID()), 'a banned member edits nothing');

        $this->swapUser($admin);
        $post->delete();
    }

    // Catches: the ban's reason, the administrator or the word "banned" leaking into what the member's profile gives out.
    public function testTheBanIsNotInTheMembersPublicData(): void
    {
        $admin = $this->member('banadmin', true);
        $member = $this->member('banmember');
        $reason = 'banreason' . bin2hex(random_bytes(4));
        $member->ban($reason, $admin->getID());
        $member->save(true);
        $stored = $this->fresh($member);

        foreach ([json_encode($stored), json_encode($stored->jsonLDSerialise())] as $json) {
            $this->assertStringNotContainsString($reason, (string) $json);
            $this->assertStringNotContainsString((string) $admin->getID(), (string) $json);
            $this->assertStringNotContainsString('banned', (string) $json);
            $this->assertStringNotContainsString('ban_reason', (string) $json);
        }
    }

    // Catches: a ban that hides the profile when it was not asked to, or a hidden profile that is not kept when the member is banned again.
    public function testTheProfileIsHiddenOnlyWhenTheBanSaysSo(): void
    {
        $admin = $this->member('banadmin', true);
        $member = $this->member('banmember');

        $member->ban('r', $admin->getID());
        $this->assertTrue($member->isBanned());
        $this->assertFalse($member->isHiddenByBan());

        $member->ban('r', $admin->getID(), true);
        $this->assertTrue($member->isHiddenByBan());
        $member->unban();
        $this->assertFalse($member->isHiddenByBan());
    }
}
