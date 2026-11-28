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
 * A form token is a secret of its session: no recording holds one. The scenario is run on two sites, so that a capture that is verified records each
 * case twice (a site that has been through it answers some cases differently).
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

    protected static function passes(): int
    {
        return 1;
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

    /** The scenario changes the site, so each recording of a capture that is verified is made on a site of its own: this is the first. */
    public function testTheSiteSettingsAndTheHomePageSettingsAreSaved(): void
    {
        $this->scenario();
    }

    /** The same scenario on another site: in a capture that is verified, the second recording of each case; otherwise it holds the same answers again. */
    public function testTheSameScenarioOnAnotherSiteAnswersTheSame(): void
    {
        $this->scenario();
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
        $this->postSiteSettings($refusing, ['walled_garden' => 'true', 'title' => 'Saved While Private']);
        $this->assertTrue((bool) $this->storedSettings()['walled_garden'], 'a save that leaves the box ticked does not open the site');
        $this->postSiteSettings($refusing, ['title' => 'Opened']);
        $this->assertFalse((bool) $this->storedSettings()['walled_garden'], 'unticking the box opens it');
    }

    /**
     * A save made from a page loaded earlier keeps what other code stored in the settings since: the form's request reads the settings when it begins,
     * and writes the document it read with the form's fields changed. Catches: the closed accounts, the export's state or a plugin's settings lost
     * because the administrator saved the site settings.
     */
    public function testSavingTheFormFromAPageLoadedEarlierKeepsWhatOtherCodeStoredSince(): void
    {
        $this->seedPermalinkContent();
        $this->assertSame(200, $this->site()->request('GET', '/admin/', $this->asViewer('admin'))->status, 'the form is loaded');
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->portability_tracked = [["id" => "a-file", "kind" => "archive"]]; $config->closed_accounts = ["https://example.com/view/gone"]; $config->save(); return true;');

        $this->postSiteSettings(new HttpSiteClient($this->startExtraServer([])), ['title' => 'Saved From An Old Page']);

        $stored = $this->storedSettings();
        $this->assertSame('Saved From An Old Page', $stored['title']);
        $this->assertSame([['id' => 'a-file', 'kind' => 'archive']], $stored['portability_tracked']);
        $this->assertSame(['https://example.com/view/gone'], $stored['closed_accounts']);
    }

    /**
     * A setting the server fixes (`config.ini` or the environment) is not changed by the form: the page answers as it always did, the value the server
     * fixes stays, and what the form sets that the server does not fix is stored. Catches: a save that crashes on, or silently rewrites, a pinned setting.
     */
    public function testASettingTheServerFixesIsNotChangedByTheForm(): void
    {
        $this->seedPermalinkContent();
        $pinned = new HttpSiteClient($this->startExtraServer(['IDNO_TITLE' => 'Fixed By The Server']));

        $answer = $this->postSiteSettings($pinned, ['title' => 'Typed In The Form', 'description' => 'Typed Summary']);
        $page = $pinned->request('GET', '/admin/', $this->asViewer('admin'));

        $this->assertSame([$this->baseUrl() . 'admin/'], $answer->lines('location'));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('value="Fixed By The Server"', $page->body);
        $this->assertStringContainsString('value="Typed Summary"', $page->body);
        $this->assertSame('Typed Summary', $this->storedSettings()['description']);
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
}
