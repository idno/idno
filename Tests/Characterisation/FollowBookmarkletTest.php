<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The follow bookmarklet (`/account/settings/following/bookmarklet/`) over HTTP, on a site of each test's own (a follow changes it): the page fetches an
 * address a member typed and offers the people it describes, and its form follows one of them. What the page says and does with each kind of input is
 * held by `Tests\Unit\Http\Controller\Account\FollowPagesTest`; this test holds what the real fetch, parser and store make of it.
 *
 * The pages the member types are real: the site fetches each from `http://93.184.216.34/<name>`, a public address that the test environment answers from the
 * site's own `/_test/remote/<name>` (`Tests\Fixtures\RemoteDocumentController`). Any other address, a private one included, is refused by the test
 * environment's own no-network client before the remote client's private-address check is reached: the page cannot be fetched either way. That refusal of a
 * private address is held by `RemoteFetchCallSitesTest` and `RemoteFetchRefusalTest`.
 */
final class FollowBookmarkletTest extends PermalinkSiteCase
{
    /** The address the pages are fetched from. */
    private const REMOTE = 'http://93.184.216.34/';

    private const BOOKMARKLET = '/account/settings/following/bookmarklet/';

    /** Seeds no posts of Bob's content types: the tests do not read them. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** Lets the site fetch pages from the public stand-in address, answered by the test's own remote-document page, and turns debug output off. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80', 'IDNO_DEBUG' => 'false'];
    }

    /** Stores a page another server would serve, and returns its address. */
    private function remotePage(string $name, string $html, int $status = 200): string
    {
        $stored = $this->site()->request('PUT', '_test/remote/' . $name . '?status=' . $status, ['Content-Type' => 'text/html'], $html);
        $this->assertSame(204, $stored->status);

        return self::REMOTE . $name;
    }

    /** Opens the bookmarklet page as the member, for the address a person is on. */
    private function bookmarklet(string $address): SiteResponse
    {
        return $this->site()->request('GET', self::BOOKMARKLET . '?u=' . rawurlencode($address), $this->asViewer('member'));
    }

    /**
     * Submits the bookmarklet's follow form as the member, from the page of the people she follows.
     *
     * @param array<string, string> $fields form fields to send, added to the form token
     */
    private function follow(array $fields): SiteResponse
    {
        return $this->site()->request('POST', self::BOOKMARKLET, $this->asViewer('member', ['Referer' => $this->baseUrl() . 'account/settings/following/']), ['__bTk' => $this->tokenOf('member')] + $fields);
    }

    /**
     * Reads the people a bookmarklet page offers to follow.
     *
     * @return list<string> the addresses of the people a form offers to follow, in order
     */
    private static function offered(string $body): array
    {
        preg_match_all('~<input type="hidden" name="urls\[\]" value="([^"]*)"~', $body, $m);

        return $m[1];
    }

    /** @return list<string> the uuids of the people Carol follows */
    private function following(): array
    {
        $uuids = $this->runInSite('$u = \Idno\Entities\User::getByHandle(\'carol\'); return $u->getFollowingUUIDs();');
        $this->assertIsArray($uuids);

        return array_values($uuids);
    }

    /** Catches: the h-cards of a fetched page not being offered, a person marked up twice offered twice, or a page with no markup offering nobody. */
    public function testTheBookmarkletOffersEachPersonAPageDescribesOnce(): void
    {
        $this->seedPermalinkContent();
        $card = static fn (string $name, string $url, string $extra = ''): string => '<div class="h-card"><a class="p-name u-url" href="' . $url . '">' . $name . '</a>' . $extra . '</div>';
        $page = static fn (string $body, string $title = 'A page'): string => '<!doctype html><html><head><title>' . $title . '</title></head><body>' . $body . '</body></html>';

        $one = $this->bookmarklet($this->remotePage('one-card', $page($card('Remote Friend', 'https://friend.example/', '<img class="u-photo" src="https://friend.example/me.jpg" alt=""><span class="p-nickname">rfriend</span>'))));
        $this->assertSame(200, $one->status, 'one card');
        $this->assertSame(['https://friend.example/'], self::offered($one->body), 'one card');
        $this->assertStringContainsString('name="photo" value="https://friend.example/me.jpg"', $one->body, 'the card\'s photo is carried to the follow');
        $this->assertStringContainsString('Remote Friend', $one->body);

        $two = $this->bookmarklet($this->remotePage('two-cards', $page($card('First Person', 'https://first.example/') . $card('Second Person', 'https://second.example/') . $card('First Again', 'https://first.example/'))));
        $this->assertSame(200, $two->status, 'two cards');
        $this->assertSame(['https://first.example/', 'https://second.example/'], self::offered($two->body), 'each person once');

        // a page with no markup: the page itself is offered, under its title, with a warning whose link works
        $plain = $this->remotePage('no-markup', $page('<p>Nothing marked up here.</p>', 'A Plain Page'));
        $answer = $this->bookmarklet($plain);
        $this->assertSame(200, $answer->status, 'no markup');
        $this->assertSame([$plain], self::offered($answer->body), 'the page is offered as itself');
        $this->assertStringContainsString('A Plain Page', $answer->body);
        $this->assertMatchesRegularExpression('~<a href="http://microformats\.org/[^"\\\\]*">~', $answer->body, 'the warning links to the microformats page');
        $this->assertStringNotContainsString('\\"', $answer->body, 'no backslashes in the markup');
    }

    /** Catches: a page that cannot be fetched being the 500 page (logged as a failure and mailed to the administrator) rather than a 400 the member reads. */
    public function testAPageThatCannotBeFetchedIsRefusedOnTheFollowingPage(): void
    {
        $this->seedPermalinkContent();
        $cases = [
            'a public address nothing answers from' => 'http://93.184.216.35/nothing-here',
            'a private address' => 'http://10.0.0.5/profile',
            'a page that answers nothing' => $this->remotePage('empty-page', '', 404),
        ];
        foreach ($cases as $case => $address) {
            $answer = $this->bookmarklet($address);
            $this->assertSame(400, $answer->status, $case);
            $this->assertStringContainsString('class="idno-bookmarklet"', $answer->body, $case . ': the following settings page');
            $this->assertSame([], self::offered($answer->body), $case);
        }
    }

    /** Catches: a follow not stored, a second follow of one person stored twice, a member of the site not followed, or a refused follow storing anything. */
    public function testAFollowIsStoredOnceAndARefusedOneChangesNothing(): void
    {
        $this->seedPermalinkContent();
        $this->assertSame([], $this->following());

        $remote = ['uuid' => 'https://friend.example/', 'name' => 'Remote Friend', 'nickname' => 'rfriend', 'email' => 'friend@example.com'];
        $answer = $this->follow($remote);
        $this->assertSame(302, $answer->status, 'a follow');
        $this->assertSame($this->baseUrl(), $answer->header('Location'), 'a follow');
        $this->assertCount(1, $this->following(), 'the person is followed');

        $this->assertSame(302, $this->follow($remote)->status, 'a second follow');
        $this->assertCount(1, $this->following(), 'a second follow adds nobody');

        $bob = $this->runInSite('return \Idno\Entities\User::getByHandle(\'bob\')->getUUID();');
        $this->assertSame(302, $this->follow(['uuid' => $this->baseUrl() . 'profile/bob', 'name' => 'Bob', 'nickname' => 'bob', 'email' => 'bob@example.com'])->status, 'a member of the site');
        $this->assertCount(2, $this->following(), 'a member of this site is followed');
        $this->assertContains($bob, $this->following(), 'as the member, not a copy');

        $refused = [
            'no address' => ['name' => 'Nobody', 'nickname' => 'nobody', 'email' => 'nobody@example.com'],
            'a member of this site nobody is' => ['uuid' => $this->baseUrl() . 'profile/nobody-here', 'name' => 'Nobody', 'nickname' => 'nobody', 'email' => 'nobody@example.com'],
        ];
        foreach ($refused as $case => $fields) {
            $answer = $this->follow($fields);
            $this->assertSame(400, $answer->status, $case);
            $this->assertStringContainsString('class="idno-bookmarklet"', $answer->body, $case . ': the following settings page');
            $this->assertCount(2, $this->following(), $case . ' follows nobody');
        }
    }
}
