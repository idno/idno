<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the two pages that save the site's settings answer, recorded from the legacy pages over HTTP on a site of the test's own (a save changes it):
 * the site settings (`/admin/`: every field set, every box unticked, the privacy box on a site that may not be made private, a posted address) and the
 * content types of the home page (`/admin/homepage/`: two types, none, a value that is not a list), each followed by the page the browser loads
 * next, which shows what was stored. The answers are `Tests/Characterisation/fixtures/answers/admin-settings/`, kept as the status, the headers and
 * the page's `<main>` (`RECORD_MAIN_ONLY`); each case is a literal, in the call. The viewer is `admin` (Ada).
 *
 * A form token is a secret of its session: no recording holds one. A capture that is verified records each case on two sites.
 */
final class AdminSettingsAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'admin-settings';

    protected const RECORD_MAIN_ONLY = true;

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

    /** The site settings, as the form posts them: a box that is ticked sends `true`, one that is not sends nothing. @return array<string, string> */
    private static function everyField(): array
    {
        return [
            'title' => 'Saved Settings Site',
            'description' => 'What the saved site is about',
            'homepagetitle' => '  A Saved Home Page  ',
            'items_per_page' => '15',
            'single_user' => 'true',
            'open_registration' => 'true',
            'walled_garden' => 'true',
            'show_privacy' => 'true',
            'hub' => 'https://hub.example/websub',
            'user_avatar_favicons' => 'true',
            'share_backup_url' => 'https://images.example/share.png',
            'indieweb_reference' => 'true',
            'indieweb_citation' => 'true',
        ];
    }

    /**
     * Each save changes the site, so a capture that is verified records each case on a site of its own: it runs the scenario on a second, new site and the
     * answers must be the same. An ordinary run compares the recordings once, as every other class does.
     */
    public function testTheSiteSettingsAndTheHomePageSettingsAreSaved(): void
    {
        $this->scenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
    }

    /** One pass of a request: the scenario above runs on two sites to verify a capture, so a request is never repeated on one. */
    protected static function passes(): int
    {
        return 1;
    }

    private function scenario(): void
    {
        $this->seedPermalinkContent();
        $token = static fn (self $test): array => ['__bTk' => $test->tokenOf('admin')];

        // every field set (the privacy boxes included), and the page the browser loads next
        $this->record('save-admin', 'POST', '/admin/', [], 'admin', $token($this) + self::everyField());
        $this->record('save-admin-next', 'GET', '/admin/', [], 'admin');

        // every box unticked: a box that is absent from the request is off, and the text fields that are empty are left as they were
        $this->record('save-admin-unticked', 'POST', '/admin/', [], 'admin', $token($this) + ['title' => 'Unticked Site', 'description' => '', 'homepagetitle' => '', 'items_per_page' => '', 'hub' => '', 'share_backup_url' => '']);
        $this->record('save-admin-unticked-next', 'GET', '/admin/', [], 'admin');

        // a site that may not be made private: the box is posted and the site stays open (served by a second server of the same site that has the refusal)
        $refusing = new HttpSiteClient($this->startExtraServer(['IDNO_TEST_REFUSE_PRIVATE_SITE' => '1']));
        $fields = ['title' => 'Not Private', 'walled_garden' => 'true', 'open_registration' => 'true'];
        $answer = $refusing->request('POST', '/admin/', $this->asViewer('admin'), $token($this) + $fields);
        $this->assertRecordedAnswer(static::GROUP, 'save-admin-private-not-allowed', $this->rebased($answer, $refusing->baseUrl()));
        $this->record('save-admin-private-not-allowed-next', 'GET', '/admin/', [], 'admin');

        // an address in the request: the form has no such field, and the legacy page took it as the site's address for the rest of the request
        $this->record('save-admin-posted-url', 'POST', '/admin/', [], 'admin', $token($this) + ['title' => 'Posted Address Site', 'url' => 'https://elsewhere.example/']);
        $this->record('save-admin-posted-url-next', 'GET', '/admin/', [], 'admin');

        // the content types of the home page
        $slugs = $this->runInSite('return \Idno\Common\ContentType::getRegisteredCategorySlugs();');
        $this->assertIsArray($slugs);
        $this->assertGreaterThanOrEqual(3, count($slugs));
        $this->record('homepage-save-admin', 'POST', '/admin/homepage/', [], 'admin', $token($this) + ['default_feed_content' => [$slugs[1], $slugs[0]]]);
        $this->record('homepage-save-admin-next', 'GET', '/admin/homepage/', [], 'admin');
        $this->record('homepage-save-admin-text', 'POST', '/admin/homepage/', [], 'admin', $token($this) + ['default_feed_content' => 'x']);
        $this->record('homepage-save-admin-text-next', 'GET', '/admin/homepage/', [], 'admin');
        $this->record('homepage-save-admin-none', 'POST', '/admin/homepage/', [], 'admin', $token($this));
        $this->record('homepage-save-admin-none-next', 'GET', '/admin/homepage/', [], 'admin');
    }
    /** The settings document as stored, or one setting of it. @return array<string, mixed> */
    private function storedSettings(): array
    {
        $document = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findLatest("config");');
        $this->assertIsArray($document);

        return $document;
    }

    /** A POST of the site settings to a server of the same site (one with the environment the test needs), as the administrator. */
    private function postSiteSettings(HttpSiteClient $server, array $fields): SiteResponse
    {
        $answer = $server->request('POST', '/admin/', $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin')] + $fields);
        $this->assertSame(302, $answer->status);

        return $this->rebased($answer, $server->baseUrl());
    }

    /**
     * A request that names the site's address, host or path changes none of them, for the listeners of the save or for where the administrator is sent.
     * Catches: a site settings form that sends the administrator to another host, or that lets a plugin's `admin/home/save` listener act on an address
     * the request chose (the legacy page set the address to `/`, or to the posted one, for the listeners).
     */
    public function testAPostedUrlChangesNothingAndTheFormReturnsToTheSite(): void
    {
        $this->seedPermalinkContent();
        $log = sys_get_temp_dir() . '/idno-admin-save-' . bin2hex(random_bytes(6));
        try {
            $server = new HttpSiteClient($this->startExtraServer(['IDNO_TEST_RECORD_ADMIN_SAVE' => $log]));
            $before = $this->storedSettings();

            $answer = $this->postSiteSettings($server, ['title' => 'Renamed By The Form', 'url' => 'https://elsewhere.example/', 'host' => 'elsewhere.example', 'path' => '/tmp/elsewhere']);
            $plain = $this->postSiteSettings($server, ['title' => 'Renamed Again']);

            $this->assertSame([$this->baseUrl() . 'admin/'], $answer->lines('location'), 'the administrator is sent to the site\'s configured address');
            $this->assertSame([$this->baseUrl() . 'admin/'], $plain->lines('location'));
            $events = array_map(static fn (string $line): array => json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents($log)))));
            $this->assertCount(2, $events, 'the listeners of the save ran for each save');
            foreach ($events as $event) {
                $this->assertSame($server->baseUrl(), $event['url'], 'a listener sees the site\'s own address');
                $this->assertSame((string) parse_url($server->baseUrl(), PHP_URL_HOST), $event['host']);
                $this->assertStringNotContainsString('elsewhere', (string) $event['path']);
            }
            $this->assertSame('Renamed By The Form', $events[0]['title'], 'what the form sets is set when the listeners run');
            $after = $this->storedSettings();
            foreach (['url', 'host', 'path'] as $name) {
                $this->assertSame($before[$name] ?? null, $after[$name] ?? null, $name . ' is not a setting the form changes');
            }
            $this->assertSame('Renamed Again', $after['title']);
        } finally {
            @unlink($log);
        }
    }

    /**
     * A box that is not ticked turns its setting off and one that is ticked turns it on, for each of the three that decide who may see or join the site.
     * Catches: a save that leaves registration open, the site private or the home page showing one person's profile because the box was left out.
     */
    public function testAnUntickedBoxTurnsItsSettingOffAndATickedOneTurnsItOn(): void
    {
        $this->seedPermalinkContent();
        $names = ['single_user', 'open_registration', 'walled_garden'];
        $server = new HttpSiteClient($this->startExtraServer([]));

        $this->postSiteSettings($server, ['single_user' => 'true', 'open_registration' => 'true', 'walled_garden' => 'true']);
        $on = $this->storedSettings();
        $this->postSiteSettings($server, ['title' => 'Now Unticked']);
        $off = $this->storedSettings();
        $this->postSiteSettings($server, ['open_registration' => 'true']);
        $one = $this->storedSettings();

        foreach ($names as $name) {
            $this->assertTrue((bool) $on[$name], $name . ' is on when its box is ticked');
            $this->assertFalse((bool) $off[$name], $name . ' is off when its box is not sent');
        }
        $this->assertTrue((bool) $one['open_registration']);
        $this->assertFalse((bool) $one['single_user']);
        $this->assertFalse((bool) $one['walled_garden']);
    }

    /**
     * A site that may not be made private cannot be made so by the form, but a site that is private already is not opened by a save that leaves its box
     * ticked (the form shows the box ticked): unticking it is how the administrator opens it. Catches: a plugin that limits the site's privacy, or any
     * other settings save, silently making a private site public.
     */
    public function testASitePrivateThatMayNotBeMadePrivateStaysPrivateUntilItsBoxIsUnticked(): void
    {
        $this->seedPermalinkContent();
        $open = new HttpSiteClient($this->startExtraServer([]));
        $refusing = new HttpSiteClient($this->startExtraServer(['IDNO_TEST_REFUSE_PRIVATE_SITE' => '1']));

        $this->postSiteSettings($refusing, ['walled_garden' => 'true']);
        $this->assertFalse((bool) ($this->storedSettings()['walled_garden'] ?? false), 'a site that may not be made private is not made private');

        $this->postSiteSettings($open, ['walled_garden' => 'true']);
        $this->assertTrue((bool) $this->storedSettings()['walled_garden']);
        $form = $refusing->request('GET', '/admin/', $this->asViewer('admin'))->body;
        $this->assertMatchesRegularExpression('/name="walled_garden" value="true"\s+checked/', $form, 'the form draws the box ticked for a private site whose plugin refuses privacy: saving it as drawn keeps the site private');
        $this->postSiteSettings($refusing, ['walled_garden' => 'true', 'title' => 'Saved While Private']);
        $this->assertTrue((bool) $this->storedSettings()['walled_garden'], 'a save that leaves the box ticked does not open the site');
        $this->postSiteSettings($refusing, ['title' => 'Opened']);
        $this->assertFalse((bool) $this->storedSettings()['walled_garden'], 'unticking the box opens it');
    }

    /**
     * Which content types the home page lists is stored for the types the site has only, in the order the form sent them, each once; anything else the
     * request names is dropped, and what is left of nothing is every type. The administrator is told once, on the next page. Catches: a request that fills
     * the settings with names that are no content type (they are read at every home page), and a save that says nothing.
     */
    public function testTheHomePageKeepsOnlyContentTypesTheSiteHasInTheOrderPosted(): void
    {
        $this->seedPermalinkContent();
        $slugs = $this->runInSite('return \Idno\Common\ContentType::getRegisteredCategorySlugs();');
        $this->assertIsArray($slugs);
        $server = new HttpSiteClient($this->startExtraServer([]));
        $post = fn (array $fields): SiteResponse => $server->request('POST', '/admin/homepage/', $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin')] + $fields);

        $this->assertSame(302, $post(['default_feed_content' => [$slugs[2], 'no-such-type', $slugs[0], $slugs[2], 'Idno\\Entities\\User', ['nested']]])->status);
        $this->assertSame([$slugs[2], $slugs[0]], $this->storedSettings()['default_feed_content']);
        $next = $server->request('GET', '/admin/homepage/', $this->asViewer('admin'));
        $this->assertStringContainsString('The default homepage content types were saved.', $next->body);
        $again = $server->request('GET', '/admin/homepage/', $this->asViewer('admin'));
        $this->assertStringNotContainsString('The default homepage content types were saved.', $again->body, 'a message is shown once');

        $post(['default_feed_content' => ['no-such-type']]);
        $this->assertFalse($this->storedSettings()['default_feed_content'], 'no content type the site has is no choice');
    }
    /**
     * Only an administrator's browser session saves the settings: a member with a valid form token and a signed request of the administrator (an API
     * key is never an administrator) are refused, for both pages, and nothing changes. Catches: a member or an API client renaming the site, opening
     * registration or changing which types the home page lists.
     */
    public function testNoOneButAnAdministratorsSessionSavesTheSettings(): void
    {
        $this->seedPermalinkContent();
        $before = $this->storedSettings();
        $adaKey = $this->storedKeyOf('ada');

        foreach (['/admin/' => ['title' => 'Taken Over', 'open_registration' => 'true'], '/admin/homepage/' => ['default_feed_content' => ['photos']]] as $path => $fields) {
            $member = $this->site()->request('POST', $path, $this->asViewer('member'), ['__bTk' => $this->tokenOf('member')] + $fields);
            $signed = $this->site()->request('POST', $path, self::signedHeadersFor('ada', $adaKey, $path), $fields);

            $this->assertSame(403, $member->status, $path . ': a member');
            $this->assertSame(403, $signed->status, $path . ': a signed request of the administrator');
        }
        $this->assertSame($before, $this->storedSettings(), 'nothing was stored');
    }
    /**
     * A hub that is not a plain web address is refused by the form and the stored one stays (the rest of the form is saved, and the page says why); and a
     * hub stored before it was checked is not advertised: the page still loads and no `Link` header is forged. Catches: a `>` in the hub appending links
     * (an authorization endpoint of someone else's) to every page, and a line break in it making every page fail.
     */
    public function testAHubThatIsNoPlainAddressIsRefusedAndNeverAdvertised(): void
    {
        $this->seedPermalinkContent();
        $server = new HttpSiteClient($this->startExtraServer([]));
        $this->postSiteSettings($server, ['hub' => 'https://hub.example/websub']);

        $this->postSiteSettings($server, ['hub' => 'https://hub.example/>; rel="authorization_endpoint", <https://evil.example/auth', 'title' => 'Saved With A Bad Hub']);
        $page = $server->request('GET', '/admin/', $this->asViewer('admin'));

        $stored = $this->storedSettings();
        $this->assertSame('https://hub.example/websub', $stored['hub'], 'the hub is as it was');
        $this->assertSame('Saved With A Bad Hub', $stored['title'], 'the rest of the form is saved');
        $this->assertStringContainsString('The WebSub hub must be a web address', html_entity_decode($page->body));
        $this->assertStringNotContainsString('evil.example', $page->body);

        foreach (['https://hub.example/>; rel="authorization_endpoint", <https://evil.example/auth', "https://hub.example/\r\nX-Forged: yes", 'https://user:seed-hub-password@hub.example/'] as $bad) {
            $this->runInSite('$config = \\Idno\\Core\\Idno::site()->config(); $config->hub = ' . $this->literal($bad) . '; $config->save(); return true;');
            $home = $server->request('GET', '/');
            $this->assertSame(200, $home->status, 'a page loads with a bad stored hub');
            $this->assertStringNotContainsString('evil.example', implode("\n", $home->lines('link')));
            $this->assertSame([], $home->lines('x-forged'));
            $this->assertNotContains('rel="hub"', array_map(static fn (string $l): string => substr($l, (int) strrpos($l, ';') + 2), $home->lines('link')), 'a bad hub is not advertised in a header');
            // nor in the page's head, nor in a feed
            $feeds = [$home->body, $server->request('GET', '/?_t=rss')->body, $server->request('GET', '/?_t=jsonfeed')->body];
            foreach ($feeds as $i => $body) {
                $this->assertStringNotContainsString('rel="hub"', $body, 'feed ' . $i);
                $this->assertStringNotContainsString('rel=\'hub\'', $body);
                $this->assertStringNotContainsString('evil.example', $body, 'feed ' . $i);
                $this->assertStringNotContainsString('seed-hub-password', $body, 'feed ' . $i);
                $this->assertStringNotContainsString('"hubs"', $body, 'feed ' . $i);
            }
            $form = $server->request('GET', '/admin/', $this->asViewer('admin'))->body;
            $this->assertStringContainsString('id="error-hub"', $form, 'the administrator is told the stored hub is not used (the field shows it, escaped, so it can be corrected)');
        }

        $this->runInSite('$config = \\Idno\\Core\\Idno::site()->config(); $config->hub = "https://hub.example/ok"; $config->save(); return true;');
        $good = $server->request('GET', '/');
        $this->assertStringContainsString('<link href="https://hub.example/ok" rel="hub"/>', $good->body, 'a plain hub is advertised in the head');
        $this->assertStringNotContainsString('id="error-hub"', $server->request('GET', '/admin/', $this->asViewer('admin'))->body);
    }

    /**
     * Items per page is from 1 to 100: a number outside that is refused with a message and the stored one stays. Catches: a setting that makes the home
     * page load every post on the site.
     */
    public function testItemsPerPageOutsideOneToAHundredIsRefused(): void
    {
        $this->seedPermalinkContent();
        $server = new HttpSiteClient($this->startExtraServer([]));

        $this->postSiteSettings($server, ['items_per_page' => '100']);
        $this->assertSame(100, (int) $this->storedSettings()['items_per_page']);
        foreach (['101', '99999999999999999999', '0', '-3', 'lots'] as $bad) {
            $this->postSiteSettings($server, ['items_per_page' => $bad]);
            $this->assertSame(100, (int) $this->storedSettings()['items_per_page'], $bad . ' is refused');
        }
        $this->postSiteSettings($server, ['items_per_page' => '1']);
        $this->assertSame(1, (int) $this->storedSettings()['items_per_page']);
    }
}
