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
}
