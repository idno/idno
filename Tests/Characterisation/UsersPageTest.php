<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;

/**
 * The administrator's Users page (`/admin/users/`) and the user search (`/search/users/`), over HTTP on a site of the test's own (each action changes
 * it). The viewer is `admin` (Ada). What each action does to the store is `Tests\Kernel\LegacyMembersTest`'s, which action a form asks for is
 * `Tests\Unit\Http\Controller\Admin\UsersControllerTest`'s; rights given and taken away, oneself and the last administrator are
 * `Tests\Kernel\Admin\UserAdminByIdTest`'s and `AdminUsersInvitationsTest`'s, deleting a member `AccountDeletionTest`'s, and what a member may search
 * `Tests\Pages\Search\UserSearchAccessTest`'s. Mail goes through the recording transport: nothing is sent.
 */
final class UsersPageTest extends PermalinkSiteCase
{
    /** Leaves out the posts the base class seeds, which this page does not need. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** Empties the recording mail transport. */
    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    /** Empties the recording mail transport, so that no mail is left for the next test. */
    protected function tearDown(): void
    {
        try {
            RecordingMailTransport::drain();
            parent::tearDown();
        } finally {
            RecordingMailTransport::drain();
        }
    }

    /**
     * Posts the form of the Users page as the viewer, with the viewer's form token, and returns the answer.
     *
     * @param array<string, string> $fields The form fields to send, such as the action.
     */
    private function act(array $fields, string $viewer = 'admin'): SiteResponse
    {
        return $this->site()->request('POST', '/admin/users/', $this->asViewer($viewer), ['__bTk' => $this->tokenOf($viewer)] + $fields);
    }

    /** Whether the member with the handle is an administrator in the site's store. */
    private function isAdministrator(string $handle): bool
    {
        return (bool) $this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return $u ? !empty($u->admin) : false;');
    }

    /** @return list<string> the addresses invited, sorted */
    private function invited(): array
    {
        $found = $this->runInSite('return \Idno\Entities\Invitation::unrestricted(static fn () => array_map(static fn ($i) => (string) $i->email, \Idno\Entities\Invitation::all()));');
        $this->assertIsArray($found);
        sort($found);

        return $found;
    }

    /** @return list<string> the blocked addresses as stored, sorted */
    private function blocked(): array
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);
        $blocked = array_map('strtolower', array_values((array) ($document['blocked_emails'] ?? [])));
        sort($blocked);

        return $blocked;
    }

    /**
     * Addresses blocked from the page are stored and unblocked from it, and an invitation goes to none of them, to no member and to nothing that is no
     * address. Catches: a block that is not stored, an unblock that leaves the address blocked, and an invitation mailed to a blocked address or a member.
     */
    public function testBlockedAddressesAreStoredAndAnInvitationSkipsThemMembersAndWhatIsNoAddress(): void
    {
        $this->seedPermalinkContent();

        $this->assertSame(302, $this->act(['action' => 'block_emails', 'blocked_emails' => 'spam@example.test, junk@example.test'])->status);
        $this->assertSame(['junk@example.test', 'spam@example.test'], $this->blocked());
        $this->act(['action' => 'unblock_emails', 'blocked_emails' => 'spam@example.test']);
        $this->assertSame(['junk@example.test'], $this->blocked());

        $answer = $this->act(['action' => 'invite_users', 'invitation_emails' => 'junk@example.test, bob@example.com, not an address, eve@example.test']);
        $this->assertSame([$this->baseUrl() . 'admin/users'], $answer->lines('location'), 'back to the Users page');
        $this->assertSame(['eve@example.test'], $this->invited(), 'only the address that is neither blocked nor a member\'s');
    }

    /**
     * Only an administrator's browser session acts on the Users page: a member with a valid form token and a signed request of the administrator (an API
     * key is never an administrator) are refused, and nobody is made an administrator, invited or blocked. Catches: a member making themself an
     * administrator.
     */
    public function testNoOneButAnAdministratorsSessionActsOnTheUsersPage(): void
    {
        $this->seedPermalinkContent();
        $carol = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("carol")->getID();');
        $adaKey = $this->storedKeyOf('ada');
        $blocked = $this->blocked();

        foreach ([
            'rights' => ['action' => 'add_rights', 'user' => $carol],
            'an invitation' => ['action' => 'invite_users', 'invitation_emails' => 'friend@example.test'],
            'a block' => ['action' => 'block_emails', 'blocked_emails' => 'ada@example.com'],
        ] as $case => $fields) {
            $this->assertSame(403, $this->act($fields, 'member')->status, $case . ' asked by a member');
            $this->assertSame(403, $this->site()->request('POST', '/admin/users/', self::signedHeadersFor('ada', $adaKey, '/admin/users/'), $fields)->status, $case . ' asked by a signed request');
        }
        $this->assertFalse($this->isAdministrator('carol'));
        $this->assertSame([], $this->invited());
        $this->assertSame($blocked, $this->blocked());
        $this->assertSame([], RecordingMailTransport::drain(), 'no invitation was mailed');
    }

    /**
     * The search answers JSON a browser is told not to sniff, and a sort or an order it does not have (or one sent as a list) is a 400 with a JSON error,
     * not the failure page. Catches: the Users page's search box breaking on a hand-edited address, and that failure mailed to the administrator.
     */
    public function testTheSearchAnswersJsonAndASortItDoesNotHaveIsABadRequest(): void
    {
        $this->seedPermalinkContent();

        $found = $this->site()->request('GET', '/search/users/?query=bob', $this->asViewer('admin'));
        $this->assertSame(200, $found->status);
        $this->assertSame('application/json', $found->header('Content-Type'));
        $this->assertSame('nosniff', $found->header('X-Content-Type-Options'));
        $this->assertStringContainsString('bob@example.com', (string) ($found->json()['rendered'] ?? ''));

        foreach (['?query=bob&sort=weird', '?query=bob&order=sideways', '?sort[]=created'] as $query) {
            $from = $this->logOffset();
            $bad = $this->site()->request('GET', '/search/users/' . $query, $this->asViewer('admin'));
            $this->assertSame(400, $bad->status, $query);
            $this->assertSame('application/json', $bad->header('Content-Type'), $query);
            $this->assertSame('invalid_request', $bad->json()['error'] ?? null, $query);
            $this->assertStringNotContainsString('critical', $this->logSince($from), $query . ': nothing is reported as a failure');
        }
    }
}
