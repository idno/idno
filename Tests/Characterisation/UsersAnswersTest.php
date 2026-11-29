<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;
use Tests\Support\RecordedAnswers;

/**
 * What the administrator's Users page and the user search answer, recorded from the legacy pages over HTTP on a site of the test's own (each action changes it):
 * every action of the page and each way it can go (rights given and taken away, taken away from oneself and from the last administrator, a member
 * deleted and oneself, a username released, an invitation made, refused and sent again, a member added with a wrong or a taken name, addresses blocked and
 * unblocked, an action nobody knows), each followed by the page the browser loads next, which shows the message left for it and what changed; and the
 * search, for a name, an address and a sort it does not have. The answers are `Tests/Characterisation/fixtures/answers/admin-users/`, kept as the status,
 * the headers and the page's `<main>` (`RECORD_MAIN_ONLY`; the search's JSON whole); each case is a literal, in the call. The viewer is `admin` (Ada).
 *
 * Nothing in a recording is a secret or moves with the clock. An invitation's code is a credential and its id is random: before a page is recorded each is
 * replaced by a label made from the address (`{invitation-code:dana}`), and the answer is checked to hold neither again. The times the page prints (when an
 * invitation was made, sent and expires, when a username was reserved) are put to fixed values in the site before the page is loaded. Mail goes through
 * the recording transport: nothing is sent.
 */
final class UsersAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'admin-users';

    protected const RECORD_MAIN_ONLY = true;

    private const SEARCH_WHY = 'the search is JSON sent as `application/json` with `nosniff` (it was the same text sent as `text/html`); an XHR request gets the headers of the same request that is not XHR; and each action link submits its form with `document.getElementById(...)` and submits it when it is there (the legacy page called jQuery, which the look does not load, so the link did nothing)';

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recordings are the legacy page's and are kept as they
     * were, and the scenario holds each answer to its recording but for what changed.
     */
    private const OLDER_WHY = 'the Older link of the kept-back usernames shows only when there is more than one page of them (the legacy page counted every entity of the site, so it showed the link on a site with a few dozen posts); where the page lists invitations, the script of Copy link selects the link in its field when the browser refuses the clipboard (it did nothing)';

    private const CHANGED = [
        'add-rights-next' => self::OLDER_WHY,
        'add-user-mismatched-passwords-next' => self::OLDER_WHY,
        'add-user-taken-handle-next' => self::OLDER_WHY,
        'add-user-next' => self::OLDER_WHY,
        'delete-member-next' => self::OLDER_WHY,
        'block-emails-next' => self::OLDER_WHY,
        'delete-self-next' => self::OLDER_WHY,
        'invite-admin-confirmed-next' => self::OLDER_WHY,
        'invite-admin-unconfirmed-next' => self::OLDER_WHY,
        'invite-blocked-and-member-next' => self::OLDER_WHY,
        'invite-member-next' => self::OLDER_WHY,
        'invite-too-many-next' => self::OLDER_WHY,
        'remove-rights-self-next' => self::OLDER_WHY,
        'remove-rights-last-admin-next' => self::OLDER_WHY,
        'remove-rights-next' => self::OLDER_WHY,
        'resend-next' => self::OLDER_WHY,
        'unblock-emails-next' => self::OLDER_WHY,
        'withdraw-next' => self::OLDER_WHY,
        'unknown-action-next' => self::OLDER_WHY,
        'search-admin' => self::SEARCH_WHY,
        'search-admin-xhr' => self::SEARCH_WHY,
        'search-by-email' => self::SEARCH_WHY,
        'search-bad-sort' => 'a sort or an order the search does not have is a 400 with a JSON error (the legacy page threw, and the answer was the 500 page of an exception that was reported and mailed to the administrator)',
    ];

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    protected function tearDown(): void
    {
        try {
            RecordingMailTransport::drain();
            parent::tearDown();
        } finally {
            RecordingMailTransport::drain();
        }
    }

    protected static function passes(): int
    {
        return 1;
    }

    /** The settings the site stores. @param array<string, mixed> $settings */
    private function storeSettings(array $settings): void
    {
        $this->runInSite(
            '$config = \Idno\Core\Idno::site()->config();' . "\n"
            . 'foreach (json_decode(' . $this->literal(json_encode($settings, JSON_THROW_ON_ERROR)) . ', true) as $key => $value) { $config->config[$key] = $value; }' . "\n"
            . '$config->save(); return true;'
        );
    }

    private function uuidOf(string $handle): string
    {
        return (string) $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->getUUID();');
    }

    private function isAdministrator(string $handle): bool
    {
        return (bool) $this->runInSite('$u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return $u ? !empty($u->admin) : false;');
    }

    /** Puts every time the page prints to a fixed value: an invitation's (unless it has expired) and a kept-back username's. */
    private function settle(): void
    {
        $this->runInSite(<<<'PHP'
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        \Idno\Entities\Invitation::unrestricted(static function () use ($at) {
            // each is made a minute after the one before, in the order of the addresses, so that the list is in the same order every time
            $all = \Idno\Entities\Invitation::all();
            usort($all, static fn ($a, $b): int => strcmp((string) $a->email, (string) $b->email));
            foreach ($all as $n => $invitation) {
                $invitation->created = $at('2026-03-15 12:00:00') + 60 * $n;
                if ((int) $invitation->expires > time()) {
                    $invitation->expires = $at('2036-03-29 12:00:00');
                }
                if (!empty($invitation->last_sent)) {
                    $invitation->last_sent = $at('2026-03-15 12:30:00');
                }
                $invitation->save(true);
            }
        });
        foreach (\Idno\Entities\ReservedHandle::page(100, 0) as $reserved) {
            $reserved->created = $at('2026-03-16 12:00:00');
            $reserved->save(true);
        }
        return true;
        PHP);
    }

    /** @return array<string, array{id: string, code: string}> the invitations, by the part of their address before the `@` */
    private function invitations(): array
    {
        $found = $this->runInSite(<<<'PHP'
        return \Idno\Entities\Invitation::unrestricted(static function () {
            $found = [];
            foreach (\Idno\Entities\Invitation::all() as $invitation) {
                $found[strstr((string) $invitation->email, '@', true)] = ['id' => (string) $invitation->getID(), 'code' => (string) $invitation->code];
            }
            return $found;
        });
        PHP);
        $this->assertIsArray($found);

        return $found;
    }

    /**
     * The answer with each invitation's code and id replaced by a label (a code is a credential and an id is random), so that a recording holds
     * neither. Fails when the labelled answer still holds one.
     */
    private function labelled(SiteResponse $response): SiteResponse
    {
        $from = [];
        $to = [];
        foreach ($this->invitations() as $name => $invitation) {
            $from[] = $invitation['code'];
            $to[] = '{invitation-code:' . $name . '}';
            $from[] = $invitation['id'];
            $to[] = '{invitation-id:' . $name . '}';
        }
        $swap = static fn (string $text): string => str_replace($from, $to, $text);
        $body = $swap($response->body);
        foreach ($from as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $headers = array_map(static fn ($value): string => $swap((string) $value), $response->headers);

        return new SiteResponse($response->status, $headers, $body, array_map($swap, $response->lines));
    }

    /** Records the page's own answer to the action of the administrator (a redirect) and then the page the browser loads next. @param array<string, string> $fields */
    private function act(string $case, string $next, array $fields): void
    {
        $this->record($case, 'POST', '/admin/users/', [], 'admin', ['__bTk' => $this->tokenOf('admin')] + $fields);
        $this->settle();
        if (isset(self::CHANGED[$next])) {
            $this->assertRecordedWithoutTheOlderLink($next, $this->labelled($this->site()->request('GET', '/admin/users/', $this->asViewer('admin'))));

            return;
        }
        $this->record($next, 'GET', '/admin/users/', [], 'admin', null, fn (SiteResponse $r): SiteResponse => $this->labelled($r));
    }

    /**
     * The page held to what the legacy page answered but for the Older link of the kept-back usernames, which the legacy page showed on a site with no
     * more than a page of them (it counted every entity of the site).
     */
    private function assertRecordedWithoutTheOlderLink(string $case, SiteResponse $answer): void
    {
        $recorded = (string) file_get_contents(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt');
        $without = preg_replace('~<p>\n<a href="\{site\}/admin/users\?reserved_offset=25\#reserved-handles">Older</a>\n</p>\n~', '', $recorded, -1, $removed);
        $this->assertSame(1, $removed, $case . ': the recording holds the link the legacy page showed');
        // the script of Copy link, where the page lists invitations: the clipboard call is the legacy page's, the rest is what the page does now
        $legacyCopy = <<<'JS'
                navigator.clipboard.writeText(field.value).then(function () {
                    var label = button.textContent;
                    button.textContent = button.getAttribute('data-copied');
                    setTimeout(function () {
                        button.textContent = label;
                    }, 2000);
                });
JS;
        $nowCopy = <<<'JS'
                // When the browser refuses the clipboard, the link is left selected in its field to copy by hand
                var copied = function () {
                    var label = button.textContent;
                    button.textContent = button.getAttribute('data-copied');
                    setTimeout(function () {
                        button.textContent = label;
                    }, 2000);
                };
                var selectIt = function () {
                    field.focus();
                    field.select();
                };
                selectIt();
                try {
                    navigator.clipboard.writeText(field.value).then(copied, selectIt);
                } catch (e) {
                    selectIt();
                }
JS;
        $without = str_replace($legacyCopy, $nowCopy, (string) $without, $copied);
        // the pages that list invitations hold the script, and it was found there (the others hold none)
        $this->assertSame(str_contains($recorded, 'navigator.clipboard') ? 1 : 0, $copied, $case . ': the legacy script of Copy link was found where the recording holds it');
        $this->assertStringNotContainsString('.then(function () {', $without, $case . ': no legacy clipboard call is left in the recording');
        $this->assertSame($without, self::normalise($answer, $this->baseUrl()), $case . ': what the legacy page answered, but for the Older link and the script of Copy link');
    }

    /**
     * One answer of the search, held to what the legacy page answered but for what changed on purpose: the answer is JSON sent as `application/json` with
     * `nosniff` (it was the same text sent as `text/html`). The answer is made into what the legacy page would have sent (the type put back) and compared
     * with the recording.
     * The forms of the links hold the session's form token, a secret of the session, and ids made from the time of the request: the token is replaced by
     * a label, the ids are numbered by first appearance, and the `Last-Modified` an XHR answer carries (the time of the request) is left out.
     *
     * @param array<string, string> $headers
     */
    private function searchAnswer(string $case, string $path, array $headers = []): void
    {
        $token = $this->tokenOf('admin');
        $xhr = isset($headers['X-Requested-With']);
        $answer = $this->site()->request('GET', $path, $this->asViewer('admin', $headers));
        $this->assertSame(200, $answer->status);
        $this->assertSame('application/json', $answer->header('Content-Type'), $case);
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'), $case);

        $body = str_replace($token, '{form-token}', $answer->body);
        $numbers = [];
        $body = preg_replace_callback('/\bf[0-9a-f]{13}[0-9a-f]?\b/', static function (array $m) use (&$numbers): string {
            return '{form-id:' . ($numbers[$m[0]] ??= count($numbers) + 1) . '}';
        }, $body);
        $body = preg_replace('/(name=\\\\"__bTs\\\\" value=\\\\")\d+/', '$1{time}', $body);
        $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $body);

        $lines = [];
        foreach ($answer->lines as $line) {
            if (stripos($line, 'x-content-type-options:') === 0 || stripos($line, 'last-modified:') === 0) {
                continue;
            }
            // (the legacy router sent an XHR request its own caching lines and JSON type, which a site page does not: the stated difference of every XHR GET)
            $lines[] = stripos($line, 'content-type:') === 0 && !$xhr ? 'Content-Type: text/html; charset=UTF-8' : $line;
            if ($xhr && stripos($line, 'cache-control:') === 0) {
                $lines[] = 'Cache-Control: post-check=0, pre-check=0';
            }
        }
        $legacy = new SiteResponse(200, [], $body, $lines);
        $recorded = (string) file_get_contents(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt');
        // the recording holds the legacy links' jQuery call; the page now submits the form with plain JavaScript
        $recorded = (string) preg_replace("~\\$\\('#(\\{form-id:\\d+\\})'\\)\\.submit\\(\\);~", "var f = document.getElementById('\$1'); if (f) { f.submit(); }", $recorded, -1, $replaced);
        $this->assertGreaterThan(0, $replaced, $case . ': the recording holds links that called jQuery');
        $this->assertSame($recorded, self::normalise($legacy, $this->baseUrl()), $case . ': what the legacy page answered, but for the type, nosniff and, for an XHR request, the caching lines');
    }

    /**
     * Each action changes the site, so a capture that is verified records each case on a site of its own: the scenario is run once, and when a capture
     * is verified a second time on a fresh site.
     */
    public function testEachActionOfTheUsersPageAndTheSearchAreRecorded(): void
    {
        $this->scenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
    }

    private function scenario(): void
    {
        $this->seedPermalinkContent();
        $this->settle();

        // the search, for a name, with the forms of its links (the page's script asks as an XHR request), for an address and for a sort the page does not have
        $this->searchAnswer('search-admin', '/search/users/?query=bob');
        $this->searchAnswer('search-admin-xhr', '/search/users/?query=bob', ['X-Requested-With' => 'XMLHttpRequest']);
        $this->searchAnswer('search-by-email', '/search/users/?query=' . rawurlencode('bob@example.com'));

        // a sort the page does not have: the legacy page threw, and the answer was the 500 page of the exception, reported and mailed as a failure of the site;
        // now it is a 400 with a JSON error, and nothing is reported
        $this->record('search-bad-sort', 'GET', '/search/users/?query=bob&sort=weird', [], 'admin');
        $bad = $this->site()->request('GET', '/search/users/?query=bob&sort=weird', $this->asViewer('admin'));
        $this->assertSame(400, $bad->status);
        $this->assertSame('application/json', $bad->header('Content-Type'));
        $this->assertSame('nosniff', $bad->header('X-Content-Type-Options'));
        $this->assertSame(['error' => 'invalid_request', 'message' => 'Invalid sort type weird'], $bad->json());
        $order = $this->site()->request('GET', '/search/users/?query=bob&order=sideways', $this->asViewer('admin'));
        $this->assertSame([400, 'Invalid sort order sideways'], [$order->status, $order->json()['message'] ?? null]);
        $this->assertSame(400, $this->site()->request('GET', '/search/users/?sort[]=created', $this->asViewer('admin'))->status, 'a sort sent as a list is no sort');

        $bob = $this->uuidOf('bob');
        $carol = $this->uuidOf('carol');
        $ada = $this->uuidOf('ada');

        // rights given and taken away
        $this->act('add-rights', 'add-rights-next', ['action' => 'add_rights', 'user' => $bob]);
        $this->assertTrue($this->isAdministrator('bob'));
        $this->act('remove-rights', 'remove-rights-next', ['action' => 'remove_rights', 'user' => $bob]);
        $this->assertFalse($this->isAdministrator('bob'));
        $this->act('remove-rights-self', 'remove-rights-self-next', ['action' => 'remove_rights', 'user' => $ada]);
        $this->assertTrue($this->isAdministrator('ada'));

        // the last administrator: Ada stays an administrator for the page but is no longer found when administrators are counted, so Bob, who is made
        // one, is the only one the site counts
        $this->runInSite('$u = \Idno\Entities\User::getByHandle("ada"); $u->admin = "yes"; $u->save(true); $b = \Idno\Entities\User::getByHandle("bob"); $b->setAdmin(true); $b->save(true); return true;');
        $this->act('remove-rights-last-admin', 'remove-rights-last-admin-next', ['action' => 'remove_rights', 'user' => $bob]);
        $this->assertTrue($this->isAdministrator('bob'), 'the last administrator keeps their rights');
        $this->runInSite('$u = \Idno\Entities\User::getByHandle("ada"); $u->setAdmin(true); $u->save(true); $b = \Idno\Entities\User::getByHandle("bob"); $b->setAdmin(false); $b->save(true); return true;');

        // accounts deleted: a member, and oneself
        $this->act('delete-self', 'delete-self-next', ['action' => 'delete', 'user' => $ada]);
        $this->assertTrue($this->isAdministrator('ada'), 'an administrator cannot delete themself');
        $this->act('delete-member', 'delete-member-next', ['action' => 'delete', 'user' => $carol]);
        $this->assertFalse((bool) $this->runInSite('return (bool) \Idno\Entities\User::getByHandle("carol");'));

        // the deleted member's username is kept back until it is released
        $this->act('release-handle', 'release-handle-next', ['action' => 'release_handle', 'handle' => 'carol']);

        // invitations: a member, an administrator without the box ticked and with it, too many at once, addresses that are blocked, are members or are not addresses
        $this->act('invite-member', 'invite-member-next', ['action' => 'invite_users', 'invitation_emails' => 'dana@example.test']);
        $this->act('invite-admin-unconfirmed', 'invite-admin-unconfirmed-next', ['action' => 'invite_users', 'invitation_role' => 'admin', 'invitation_emails' => 'boss@example.test']);
        $this->act('invite-admin-confirmed', 'invite-admin-confirmed-next', ['action' => 'invite_users', 'invitation_role' => 'admin', 'confirm_admin' => '1', 'invitation_emails' => 'Boss <boss@example.test>']);
        $this->act('invite-too-many', 'invite-too-many-next', ['action' => 'invite_users', 'invitation_emails' => implode(', ', array_map(static fn (int $n): string => 'person' . $n . '@example.test', range(1, 51)))]);
        $this->storeSettings(['blocked_emails' => ['blocked@example.test']]);
        $this->act('invite-blocked-and-member', 'invite-blocked-and-member-next', ['action' => 'invite_users', 'invitation_emails' => "blocked@example.test, bob@example.com, not an address, eve@example.test"]);
        $this->assertCount(3, $this->invitations(), 'dana, boss and eve: not the blocked address, the member or the one that is no address');

        // an invitation sent again (one that expired is given a new code) and one withdrawn
        $this->runInSite(<<<'PHP'
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
        $i = new \Idno\Entities\Invitation();
        $i->email = 'late@example.test';
        $i->code = str_repeat('ab', 32);
        $i->expires = (int) strtotime('2026-03-15 12:00:00 UTC');
        return (bool) $i->save(true);
        PHP);
        $this->settle();
        $this->act('resend', 'resend-next', ['action' => 'resend_invitation', 'invitation_id' => $this->invitations()['late']['id']]);
        $this->act('withdraw', 'withdraw-next', ['action' => 'remove_invitation', 'invitation_id' => $this->invitations()['dana']['id']]);
        $this->assertArrayNotHasKey('dana', $this->invitations());

        // a member added by hand: added, with passwords that differ, with a username somebody has
        $this->act('add-user', 'add-user-next', ['action' => 'add_user', 'name' => 'Fern Added', 'handle' => 'fern', 'email' => 'fern@example.test', 'password1' => 'fake-password-1', 'password2' => 'fake-password-1']);
        $this->assertTrue((bool) $this->runInSite('return (bool) \Idno\Entities\User::getByHandle("fern");'));
        $this->act('add-user-mismatched-passwords', 'add-user-mismatched-passwords-next', ['action' => 'add_user', 'name' => 'Gus', 'handle' => 'gus', 'email' => 'gus@example.test', 'password1' => 'fake-password-1', 'password2' => 'fake-password-2']);
        $this->act('add-user-taken-handle', 'add-user-taken-handle-next', ['action' => 'add_user', 'name' => 'Another Bob', 'handle' => 'bob', 'email' => 'another@example.test', 'password1' => 'fake-password-1', 'password2' => 'fake-password-1']);
        $this->assertFalse((bool) $this->runInSite('return (bool) \Idno\Entities\User::getByEmail("another@example.test");'));

        // addresses blocked and unblocked
        $this->act('block-emails', 'block-emails-next', ['action' => 'block_emails', 'blocked_emails' => "spam@example.test, junk@example.test"]);
        $this->act('unblock-emails', 'unblock-emails-next', ['action' => 'unblock_emails', 'blocked_emails' => 'spam@example.test']);

        // an action nobody knows changes nothing
        $this->act('unknown-action', 'unknown-action-next', ['action' => 'frobnicate', 'user' => $bob]);
    }
}
