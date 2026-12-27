<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Fixtures\RecordingMailTransport;
use Tests\Support\PrivateSiteTestCase;

/**
 * What the Users page and the user search ask the site (`Idno\Legacy\LegacyMembers`), on a site of the test's own, each method against what it wraps and
 * what is then stored. The adapter does the work on accounts, invitations and blocked addresses; which action a form asks for and what is said about it
 * are `UsersController`'s (a unit test), and what the page does over HTTP is `Tests\Characterisation\UsersPageTest`'s.
 */
final class LegacyMembersTest extends PrivateSiteTestCase
{
    private const SEED = <<<'PHP'
    $site = \Idno\Core\Idno::site();
    $members = new \Idno\Legacy\LegacyMembers();
    $site->session()->logUserOn(\Idno\Entities\User::getByHandle('ada'));
    $admin = static fn (string $h): bool => !empty(\Idno\Entities\User::getByHandle($h)->admin);
    PHP;

    /** Empties the mail the transport recorded. */
    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    /** Empties the mail the transport recorded, so the next test starts clean. */
    protected function tearDown(): void
    {
        RecordingMailTransport::drain();
        parent::tearDown();
    }

    /**
     * Runs the code on the site with the administrator signed in; each `%NAME%` is the PHP literal of the value given.
     *
     * @param array<string, string> $values the values to put in the code, by the name written between the `%`
     */
    private function act(string $code, array $values = []): mixed
    {
        $literals = [];
        foreach ($values as $name => $value) {
            $literals['%' . $name . '%'] = $this->literal($value);
        }

        return $this->runInSite(self::SEED . "\n" . strtr($code, $literals));
    }

    /** Adds the administrator the code runs as. */
    private function prepare(): void
    {
        $this->addUser('ada', 'correct-horse-battery-9', null, true);
    }

    /**
     * Catches: a page of members that is the wrong page or the wrong size, a count that is not the site's, a kept-back username or an invitation missing from
     * the lists, and the signed-in administrator not being who the page's refusals are asked as.
     */
    public function testTheListingIsAPageOfMembersWithTheListsAndTheCurrentMemberIsTheAdministrator(): void
    {
        $this->prepare();
        $this->addUser('bea');
        $this->addUser('cal');
        $out = $this->act(<<<'PHP'
        \Idno\Entities\Invitation::unrestricted(static function () {
            $i = new \Idno\Entities\Invitation();
            $i->email = 'dana@example.test';
            $i->code = str_repeat('ab', 32);
            $i->expires = time() + 3600;
            $i->save(true);
            $r = new \Idno\Entities\ReservedHandle();
            $r->handle = 'gone';
            $r->display = 'Gone';
            $r->save(true);
        });
        $page = $members->listing(2, 1, 0);

        return [
            'handles' => count($page['items']),
            'count' => $page['count'], 'per' => $page['items_per_page'], 'reserved' => array_column($page['reserved_handles'], 'handle'), 'total' => $page['reserved_total'],
            'offset' => $page['reserved_offset'], 'reserved_per_page' => $page['reserved_per_page'],
            'invitations' => count($page['invitations']), 'days' => $page['invitation_days'], 'batch' => $page['invitation_batch'],
            'mail' => $page['mail_configured'],
            'all' => count($members->listing(100, 0, 0)['items']),
            'past' => count($members->listing(2, 5, 0)['items']),
        ];
        PHP);

        $this->assertSame(['handles' => 2, 'count' => 3, 'per' => 2, 'reserved' => ['Gone'], 'total' => 1, 'offset' => 0, 'reserved_per_page' => 25, 'invitations' => 1, 'days' => 14, 'batch' => 50, 'mail' => $out['mail'], 'all' => 3, 'past' => 0], $out);
    }

    /**
     * Catches: the Newer and Older links of the kept-back usernames showing when there is only one page of them, because the total counted every entity
     * of the site (every member, post and invitation) and not only the reserved usernames.
     */
    public function testTheTotalOfReservedUsernamesCountsOnlyReservedUsernames(): void
    {
        $this->prepare();
        $this->addUser('bea');
        $total = $this->act(<<<'PHP'
        foreach (['one', 'two'] as $name) {
            $r = new \Idno\Entities\ReservedHandle();
            $r->handle = $name;
            $r->display = ucfirst($name);
            $r->save(true);
        }
        foreach (range(1, 30) as $n) {
            $note = new \IdnoPlugins\Status\Status();
            $note->body = 'note ' . $n;
            $note->save(true);
        }

        return $members->listing(100, 0, 0)['reserved_total'];
        PHP);

        $this->assertSame(2, $total);
    }

    /**
     * Catches: rights given to something that is not a member (a post), and the refusals of one's own rights and the last administrator's being skipped,
     * which would leave a site nobody can administer.
     */
    public function testRightsAreGivenAndTakenAwayAndRefusedForOneselfAndTheLastAdministrator(): void
    {
        $this->prepare();
        $ada = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');
        $this->addUser('bea');
        $bea = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("bea")->getID();');
        $out = $this->act(<<<'PHP'
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'a post';
        $post->setAccess('PUBLIC');
        $post->save(true);
        $r = [];
        $r['grant'] = [$members->grantAdmin(%BEA%), $admin('bea')];
        $r['grant-none'] = [$members->grantAdmin('nobody'), $members->grantAdmin($post->getID()), $members->grantAdmin('')];
        $r['revoke-self'] = [$members->revokeAdmin(%ADA%, %ADA%), $admin('ada')];
        $r['revoke'] = [$members->revokeAdmin(%BEA%, %ADA%), $admin('bea')];
        $r['revoke-none'] = [$members->revokeAdmin('nobody', %ADA%), $members->revokeAdmin($post->getID(), %ADA%)];
        $r['delete-self'] = [$members->delete(%ADA%, %ADA%), (bool) \Idno\Entities\User::getByHandle('ada')];
        $r['delete-none'] = [$members->delete('nobody', %ADA%), $members->delete($post->getID(), %ADA%), (bool) \Idno\Common\Entity::getByUUID($post->getID())];
        // the one administrator is not taken down by a member who is not counted among them
        $r['last'] = [$members->revokeAdmin(%ADA%, %BEA%), $admin('ada')];
        $r['delete-last'] = [$members->delete(%ADA%, %BEA%), (bool) \Idno\Entities\User::getByHandle('ada')];
        $r['delete'] = [$members->delete(%BEA%, %ADA%), (bool) \Idno\Entities\User::getByHandle('bea')];
        return $r;
        PHP, ['ADA' => $ada, 'BEA' => $bea]);

        $this->assertSame(['Bea', true], $out['grant']);
        $this->assertSame([null, null, null], $out['grant-none']);
        $this->assertSame([null, true], $out['revoke-self']);
        $this->assertSame(['Bea', false], $out['revoke']);
        $this->assertSame([null, null], $out['revoke-none']);
        $this->assertSame([null, true], $out['delete-self']);
        $this->assertSame([null, null, true], $out['delete-none'], 'a post is no account and is left alone');
        $this->assertSame([null, true], $out['last']);
        $this->assertSame([null, true], $out['delete-last']);
        $this->assertSame(['Bea', false], $out['delete']);
    }

    /**
     * Catches: a released username that stays kept back (nobody can ever register it again), a withdrawn invitation whose link still works, and an
     * invitation sent again that keeps its old, expired code.
     */
    public function testAUsernameIsReleasedAndInvitationsAreWithdrawnAndSentAgain(): void
    {
        $this->prepare();
        $out = $this->act(<<<'PHP'
        $made = \Idno\Entities\Invitation::unrestricted(static function () {
            $r = new \Idno\Entities\ReservedHandle();
            $r->handle = 'gone';
            $r->display = 'gone';
            $r->save(true);
            $i = new \Idno\Entities\Invitation();
            $i->email = 'late@example.test';
            $i->code = str_repeat('ab', 32);
            $i->expires = (int) strtotime('2026-03-15 12:00:00 UTC');
            $i->save(true);
            $j = new \Idno\Entities\Invitation();
            $j->email = 'gone@example.test';
            $j->code = str_repeat('cd', 32);
            $j->expires = time() + 3600;
            $j->save(true);
            return [$i->getID(), $j->getID()];
        });
        $reserved = static fn (): bool => \Idno\Core\AccountRegistry::handleIsReserved('gone');
        $r = ['released' => [$reserved(), $members->releaseHandle('gone'), $reserved(), $members->releaseHandle('gone'), $members->releaseHandle('never-kept')]];
        $find = static fn (string $e) => \Idno\Entities\Invitation::unrestricted(static fn () => \Idno\Entities\Invitation::getByEmail($e));

        $r['withdraw'] = [$members->withdrawInvitation($made[1]), (bool) $find('gone@example.test'), $members->withdrawInvitation($made[1]), $members->withdrawInvitation('nothing-here')];
        $before = $find('late@example.test');
        $r['expired'] = $before->isExpired();
        $members->resendInvitation($made[0]);
        $after = $find('late@example.test');
        $r['resent'] = [$after->isExpired(), $after->code !== str_repeat('ab', 32)];
        $members->resendInvitation('nothing-here');
        return $r;
        PHP);

        $this->assertSame([true, true, false, false, false], $out['released']);
        $this->assertSame(['gone@example.test', false, null, null], $out['withdraw']);
        $this->assertTrue($out['expired']);
        $this->assertSame([false, true], $out['resent'], 'sent again, it has its time and a new code');
    }

    /**
     * Catches: an administrator invitation made without the box ticked, an invitation that does not hold the role it was asked for or who sent it, a blocked
     * address or a member that is invited, and more than the site allows at once.
     */
    public function testInvitingMakesOneInvitationForEachAddressUnderTheRoleAskedFor(): void
    {
        $this->prepare();
        $this->addUser('bea');
        $out = $this->act(<<<'PHP'
        $c = $site->config();
        $c->config['blocked_emails'] = ['blocked@example.test'];
        $c->save();
        $find = static fn (string $e) => \Idno\Entities\Invitation::unrestricted(static fn () => \Idno\Entities\Invitation::getByEmail($e));
        $r = [];
        $members->invite('boss@example.test', 'admin', false);
        $r['unconfirmed'] = (bool) $find('boss@example.test');
        $members->invite('Boss <boss@example.test>, blocked@example.test, bea@example.com, nonsense, eve@example.test', 'admin', true);
        $boss = $find('boss@example.test');
        $r['boss'] = [$boss->getRole(), $boss->getInviterName()];
        $r['skipped'] = [(bool) $find('blocked@example.test'), (bool) $find('bea@example.com'), (bool) $find('nonsense')];
        $members->invite('eve@example.test', 'member', false);
        $r['eve'] = $find('eve@example.test')->getRole();
        $members->invite(implode(',', array_map(static fn ($n) => 'p' . $n . '@example.test', range(1, 51))), 'member', false);
        $r['too-many'] = (bool) $find('p1@example.test');
        return $r;
        PHP);

        $this->assertSame(false, $out['unconfirmed']);
        $this->assertSame(['admin', 'Ada'], $out['boss']);
        $this->assertSame([false, false, false], $out['skipped']);
        $this->assertSame('member', $out['eve'], 'asking again under another role changes it');
        $this->assertFalse($out['too-many']);
    }

    /**
     * Catches: addresses blocked that are not found in the text (or counted twice), a block that is not stored, and an unblock that leaves the
     * address blocked.
     */
    public function testAddressesAreFoundInTheTextAndBlockedAndUnblocked(): void
    {
        $this->prepare();
        $out = $this->act(<<<'PHP'
        $blocked = static fn (): array => \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest('config')['blocked_emails'] ?? [];
        $r = [];
        $r['block'] = [$members->blockEmails("a@example.test, junk, B@example.test"), $blocked()];
        $r['none'] = [$members->blockEmails('no addresses here'), $members->unblockEmails('nothing')];
        $r['unblock'] = [$members->unblockEmails('a@example.test and c@example.test'), $blocked()];
        $r['again'] = $members->unblockEmails('a@example.test');
        return $r;
        PHP);

        $this->assertSame(2, $out['block'][0], 'the two addresses in the text, not the word');
        $this->assertCount(2, $out['block'][1]);
        $this->assertSame([0, 0], $out['none']);
        $this->assertSame(1, $out['unblock'][0], 'only the address that was blocked');
        $this->assertSame(['b@example.test'], array_map('strtolower', array_values($out['unblock'][1])));
        $this->assertSame(0, $out['again'], 'an address that is not blocked is not counted');
    }

    /**
     * Catches: a search that lists everybody for a name, finds nobody by an email address, draws rows with another template than it was asked, or loses the
     * forms of its links (the "make admin" and "delete" links would do nothing).
     */
    public function testTheSearchFindsMembersByNameOrAddressAndDrawsTheRowsWithTheFormsOfTheirLinks(): void
    {
        $this->prepare();
        $this->addUser('bea', 'correct-horse-battery-9', 'bea@example.org');
        $this->addUser('cal');
        $out = $this->act(<<<'PHP'
        $site->setCurrentPage(new \Idno\Legacy\BarePage());
        $site->currentPage()->xhr = true;
        $default = 'forms/components/usersearch/user';
        $byName = $members->search('bea', 100, 0, 'created', 'desc', $default);
        $byAddress = $members->search('bea@example.org', 100, 0, 'created', 'desc', $default);
        $none = $members->search('nobody-has-this-name', 100, 0, 'created', 'desc', $default);
        $all = $members->search('', 100, 0, 'created', 'desc', $default);
        $paged = $members->search('', 1, 1, 'created', 'desc', $default);
        return [
            [$byName['count'], str_contains($byName['rendered'], 'bea')], [$byAddress['count'], str_contains($byAddress['rendered'], 'bea@example.org')],
            $none['count'], [$all['count'], substr_count($all['rendered'], 'idno-user-row')], [$paged['count'], substr_count($paged['rendered'], 'idno-user-row')],
            [str_contains($byName['rendered'], 'add_rights'), str_contains($byName['rendered'], '<form')],
        ];
        PHP);

        $this->assertSame([1, true], $out[0]);
        $this->assertSame([1, true], $out[1]);
        $this->assertSame(0, $out[2], 'nobody has that name');
        $this->assertSame([3, 3], $out[3]);
        $this->assertSame([3, 1], $out[4], 'the count is of the matches, the rows are the page');
        $this->assertSame([true, true], $out[5], 'the forms of the links are in the answer');
    }

    /**
     * Catches: the search's `sort` and `order` being checked and then ignored, so that "oldest first" and "by name" list members exactly as the default does,
     * and a page of the oldest first being the wrong end of the list.
     */
    public function testTheSearchPutsMembersInTheOrderAsked(): void
    {
        $this->prepare();
        $this->addUser('bea');
        $this->addUser('cal');
        $out = $this->act(<<<'PHP'
        $site->setCurrentPage(new \Idno\Legacy\BarePage());
        $site->currentPage()->xhr = true;
        $default = 'forms/components/usersearch/user';
        $at = static function (string $sort, string $order, int $limit = 100, int $offset = 0) use ($members, $default): array {
            $rendered = $members->search('', $limit, $offset, $sort, $order, $default)['rendered'];
            $found = [];
            foreach (['ada', 'bea', 'cal'] as $handle) {
                $position = strpos($rendered, 'profile/' . $handle);
                if ($position !== false) {
                    $found[$position] = $handle;
                }
            }
            ksort($found);

            return array_values($found);
        };
        return [
            'name asc' => $at('name', 'asc'), 'name desc' => $at('name', 'desc'),
            'newest' => $at('created', 'desc'), 'oldest' => $at('created', 'asc'),
            'name page' => $at('name', 'desc', 1, 1),
            // (the rows carry random form ids, so the pages are compared by whose profile they show)
            'oldest first page' => [$at('created', 'asc', 1, 0), $at('created', 'desc', 1, 2)],
        ];
        PHP);

        $this->assertSame(['ada', 'bea', 'cal'], $out['name asc']);
        $this->assertSame(['cal', 'bea', 'ada'], $out['name desc']);
        $this->assertSame(array_reverse($out['newest']), $out['oldest'], 'oldest first is newest first the other way round');
        $this->assertSame(['bea'], $out['name page'], 'a page is cut from the sorted list');
        $this->assertSame($out['oldest first page'][1], $out['oldest first page'][0], 'the first page of the oldest is the last of the newest');
        $this->assertCount(1, $out['oldest first page'][0]);
    }
}
