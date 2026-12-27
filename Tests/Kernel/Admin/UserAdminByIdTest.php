<?php

declare(strict_types=1);

namespace Tests\Kernel\Admin;

use Tests\Support\PrivateSiteTestCase;

/**
 * The administrators' forms on the Users page name a member by the record id, and only by it: the `user` field of a POST.
 */
final class UserAdminByIdTest extends PrivateSiteTestCase
{
    /**
     * Catches: an administrator action applied to the wrong member, or a public id accepted where an id is expected.
     */
    public function testAnAdministratorFormNamingAMemberByPublicIdChangesNobody(): void
    {
        $cookie = $this->registerUser('root');
        $publicId = $this->addUser('bea');
        $id = $this->runInSite('return \Idno\Entities\User::getByHandle("bea")->getID();');
        $this->assertIsString($id);
        $this->assertNotSame($id, $publicId);

        $this->makeAdmin($cookie, $publicId);
        $this->assertFalse($this->isAdministrator('bea'), 'a public id names nobody');

        $this->makeAdmin($cookie, $id);
        $this->assertTrue($this->isAdministrator('bea'), 'the record id names the member');
    }

    /**
     * Catches: an administrator taking away their own administration rights, or deleting their own account, because the member the form names and the
     * administrator who asks were compared by different identifiers.
     */
    public function testAnAdministratorCannotRemoveTheirOwnAccountOrRights(): void
    {
        $cookie = $this->registerUser('root');
        $this->addUser('bea', 'correct-horse-battery-9', null, true);
        $rootId = $this->runInSite('return \Idno\Entities\User::getByHandle("root")->getID();');
        $beaId = $this->runInSite('return \Idno\Entities\User::getByHandle("bea")->getID();');
        $this->assertIsString($rootId);

        // the control: the same form, naming another member, does take that member's rights away, so a refusal below is the site's and not a form that failed
        $this->post($cookie, ['user' => $beaId, 'action' => 'remove_rights']);
        $this->assertFalse($this->isAdministrator('bea'), 'the form works');

        $this->post($cookie, ['user' => $rootId, 'action' => 'remove_rights']);
        $this->post($cookie, ['user' => $rootId, 'action' => 'delete']);

        $this->assertTrue($this->isAdministrator('root'), 'still an administrator');
        $this->assertTrue((bool) $this->runInSite('return (bool) \Idno\Entities\User::getByHandle("root");'), 'the account is still there');
    }

    /** Submits the Users form to give the member with the id (or public id) administrator rights. */
    private function makeAdmin(string $cookie, string $member): void
    {
        $this->post($cookie, ['user' => $member, 'action' => 'add_rights']);
    }

    /**
     * Loads the Users page as the signed-in administrator and submits its form with the fields added to its form token.
     *
     * @param array<string, string> $fields The form fields to send (`user` and `action`) besides the form token.
     */
    private function post(string $cookie, array $fields): void
    {
        $page = $this->site()->request('GET', 'admin/users', ['Cookie' => $cookie]);
        $this->assertSame(200, $page->status);
        $this->site()->request('POST', 'admin/users', ['Cookie' => $cookie, 'Referer' => $this->baseUrl() . 'admin/users'], self::formToken($page->body, 'admin/users') + $fields);
    }

    /** Whether the member with the handle is an administrator. */
    private function isAdministrator(string $handle): bool
    {
        return (bool) $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->isAdmin();');
    }
}
