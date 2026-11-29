<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the follow bookmarklet (`/account/settings/following/bookmarklet/`) answers, recorded from the legacy page over HTTP on a site of the test's own (a
 * follow changes it): the page that fetches an address a member typed and offers the people it describes, and the form that follows one of them. The
 * answers are `Tests/Characterisation/fixtures/answers/follow/`, kept as the status, the headers and the page's `<title>` and `<main>` (`RECORD_MAIN_ONLY`).
 *
 * The pages the member types are real: the site fetches each from `http://93.184.216.34/<name>`, a public address that the test environment answers from the
 * site's own `/_test/remote/<name>` (`Tests\Fixtures\RemoteDocumentController`). Any other address, a private one included, is refused by the test
 * environment's own no-network client before the remote client's private-address check is reached: the page cannot be fetched either way. That refusal of a
 * private address is held by `RemoteFetchCallSitesTest` and `RemoteFetchRefusalTest`.
 */
final class FollowAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'follow';

    protected const RECORD_MAIN_ONLY = true;

    /** The address the pages are fetched from. */
    private const REMOTE = 'http://93.184.216.34/';

    private const REFUSED_WHY = 'what a member sent that cannot be used is a message on the following settings page at status 400, nothing reported and nobody mailed (the legacy page threw an exception: the 500 page, logged as a failure and mailed to the administrator)';

    private const NO_MARKUP_WHY = 'the warning that a page has no microformats is a working link (the legacy page printed the quotes of its markup with backslashes, so the link was broken)';

    private const CHANGED = [
        'bookmarklet-no-markup' => self::NO_MARKUP_WHY,
        'bookmarklet-unreachable' => self::REFUSED_WHY,
        'bookmarklet-private-address' => self::REFUSED_WHY,
        'bookmarklet-empty-page' => self::REFUSED_WHY,
        'bookmarklet-no-address' => self::REFUSED_WHY,
        'follow-no-address' => self::REFUSED_WHY,
        'follow-no-such-local-member' => self::REFUSED_WHY,
    ];

    /** What the refused cases say, as the page shows it (the answer of the page that replaced the legacy one). */
    private const SAYS = [
        'bookmarklet-unreachable' => 'Sorry, http://93.184.216.35/nothing-here could not be retrieved!',
        'bookmarklet-private-address' => 'Sorry, http://10.0.0.5/profile could not be retrieved!',
        'bookmarklet-empty-page' => 'Sorry, http://93.184.216.34/empty-page could not be retrieved!',
        'bookmarklet-no-address' => 'could not be retrieved!',
        'follow-no-address' => 'No UUID, please try that again!',
        'follow-no-such-local-member' => 'Sorry, that user doesn&#039;t exist!',
    ];

    /** A case the page that replaced the legacy one answers differently on purpose is held to what `SAYS` holds: a 400 that tells the member, on the following settings page. */
    private function assertRefusedWithAMessage(string $case, SiteResponse $answer): void
    {
        if (!isset(self::SAYS[$case]) || static::captureMode() !== 'compare') {
            return;
        }
        $this->assertSame(400, $answer->status, $case);
        $this->assertStringContainsString(self::SAYS[$case], $answer->body, $case);
        $this->assertStringContainsString('Following...', $answer->body, $case . ': the following settings page');
        $this->assertStringNotContainsString('Something went wrong', $answer->body, $case . ' is not the 500 page');
    }

    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** A follow changes the site, so each case is asked once (the second ask would be a different case). */
    protected static function passes(): int
    {
        return 1;
    }

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80', 'IDNO_DEBUG' => 'false'];
    }

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    /** Stores a page another server would serve, and returns its address. */
    private function remotePage(string $name, string $html, int $status = 200): string
    {
        $stored = $this->site()->request('PUT', '_test/remote/' . $name . '?status=' . $status, ['Content-Type' => 'text/html'], $html);
        $this->assertSame(204, $stored->status);

        return self::REMOTE . $name;
    }

    private function bookmarklet(string $case, string $address): SiteResponse
    {
        $answer = $this->record($case, 'GET', '/account/settings/following/bookmarklet/?u=' . rawurlencode($address), [], 'member');
        $this->assertRefusedWithAMessage($case, $answer);

        return $answer;
    }

    /**
     * The form posted, then the page the browser loads next (a message waits for it: the follow's, said once).
     *
     * @param array<string, string> $fields
     */
    private function follow(string $case, string $nextCase, array $fields, string $viewer = 'member'): SiteResponse
    {
        $answer = $this->record($case, 'POST', '/account/settings/following/bookmarklet/', ['Referer' => $this->baseUrl() . 'account/settings/following/'], $viewer, ['__bTk' => $this->tokenOf($viewer)] + $fields);
        $this->assertRefusedWithAMessage($case, $answer);
        $this->record($nextCase, 'GET', '/account/settings/following/', [], $viewer);

        return $answer;
    }

    /** @return list<string> the uuids of the people Carol follows */
    private function following(): array
    {
        $uuids = $this->runInSite('$u = \Idno\Entities\User::getByHandle(\'carol\'); return $u->getFollowingUUIDs();');
        $this->assertIsArray($uuids);

        return array_values($uuids);
    }

    /** What a member who types the address of a page is shown: the people the page describes, or the page's own title when it describes none. */
    public function testTheBookmarkletOffersThePeopleAPageDescribes(): void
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
        $card = static fn (string $name, string $url, string $extra = ''): string => '<div class="h-card"><a class="p-name u-url" href="' . $url . '">' . $name . '</a>' . $extra . '</div>';
        $page = static fn (string $body, string $title = 'A page'): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $body . '</body></html>';

        $one = $this->remotePage('one-card', $page($card('Remote Friend', 'https://friend.example/', '<img class="u-photo" src="https://friend.example/me.jpg" alt=""><span class="p-nickname">rfriend</span><a class="u-email" href="mailto:friend@example.com">mail</a>')));
        $this->bookmarklet('bookmarklet-hcard', $one);

        // the same person twice on a page is offered once, and two people are offered both
        $two = $this->remotePage('two-cards', $page($card('First Person', 'https://first.example/') . $card('Second Person', 'https://second.example/') . $card('First Again', 'https://first.example/')));
        $this->bookmarklet('bookmarklet-two-cards', $two);

        // a page with no markup: the page's own title and address are offered, with a warning
        $plain = $this->remotePage('no-markup', $page('<p>Nothing marked up here.</p>', 'A Plain Page'));
        $answer = $this->bookmarklet('bookmarklet-no-markup', $plain);
        if (static::captureMode() === 'compare') {
            $this->assertStringContainsString('<a href="http://microformats.org/wiki/microformats-2">Microformats</a>', $answer->body, 'the warning links to the microformats page');
            $this->assertStringNotContainsString('\\"', $answer->body, 'no backslashes in the markup');
        }

        // a page that cannot be fetched: a public address nothing answers from, a private one the test environment refuses, a page that answers nothing, and no address
        $this->bookmarklet('bookmarklet-unreachable', 'http://93.184.216.35/nothing-here');
        $this->bookmarklet('bookmarklet-private-address', 'http://10.0.0.5/profile');
        $this->bookmarklet('bookmarklet-empty-page', $this->remotePage('empty-page', '', 404));
        $this->assertRefusedWithAMessage('bookmarklet-no-address', $this->record('bookmarklet-no-address', 'GET', '/account/settings/following/bookmarklet/', [], 'member'));

        // following a person the page described (a remote one: a member of the site is not made again), then again, then a member of this site
        $this->assertSame([], $this->following());
        $answer = $this->follow('follow-remote', 'follow-remote-next', ['uuid' => 'https://friend.example/', 'name' => 'Remote Friend', 'nickname' => 'rfriend', 'email' => 'friend@example.com']);
        $this->assertCount(1, $this->following(), 'the person is followed');
        $this->assertContains($answer->status, [200, 302]);
        $this->follow('follow-again', 'follow-again-next', ['uuid' => 'https://friend.example/', 'name' => 'Remote Friend', 'nickname' => 'rfriend', 'email' => 'friend@example.com']);
        $this->assertCount(1, $this->following(), 'a second follow adds nobody');
        $this->follow('follow-local-member', 'follow-local-member-next', ['uuid' => $this->baseUrl() . 'profile/bob', 'name' => 'Bob', 'nickname' => 'bob', 'email' => 'bob@example.com']);
        $this->assertCount(2, $this->following(), 'a member of this site is followed');
        $this->follow('follow-no-address', 'follow-no-address-next', ['name' => 'Nobody', 'nickname' => 'nobody', 'email' => 'nobody@example.com']);
        $this->assertCount(2, $this->following());
        $this->follow('follow-no-such-local-member', 'follow-no-such-local-member-next', ['uuid' => $this->baseUrl() . 'profile/nobody-here', 'name' => 'Nobody', 'nickname' => 'nobody', 'email' => 'nobody@example.com']);
        $this->assertCount(2, $this->following());
    }
}
