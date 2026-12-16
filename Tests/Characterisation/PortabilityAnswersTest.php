<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;
use Tests\Support\RecordedAnswers;

/**
 * What the export pages answer, recorded from the legacy pages over HTTP on a site of the test's own (starting an archive changes it): the four
 * feeds a member or an administrator downloads (RSS and WXR, with and without the box for private posts ticked: the headers and the whole document, which
 * is the same every time because the posts have fixed ids, dates and words), the administrator's start of a full archive with the synchronous queue (the
 * redirect, then the export page once the archive is made), with the asynchronous queue (a second server of the same site, whose queue is
 * asynchronous: the redirect, and the export page while the export waits for a worker), a second start while one is running, and the redirect a GET of the
 * start address answers. A start that fails for want of the PHP zip extension is not recorded: the rig has it.
 *
 * The answers are `Tests/Characterisation/fixtures/answers/portability/`, kept as the status, the headers and the page's `<main>` (`RECORD_MAIN_ONLY`; a
 * feed whole); each case is a literal, in the call. The archive's file id and the times the export page prints (when the archive was made, when the export
 * was asked for) are replaced by labels before a page is recorded. Mail goes through the recording transport: nothing is sent.
 */
final class PortabilityAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'portability';

    protected const RECORD_MAIN_ONLY = true;

    private const FEED_WHY = 'a download is sent with `X-Content-Type-Options: nosniff` (the legacy page sent none)';

    /** The answers the controllers give differently from the legacy pages, on purpose, each with why. */
    private const CHANGED = [
        'account-rss' => self::FEED_WHY,
        'account-rss-allposts' => self::FEED_WHY,
        'account-wxr' => self::FEED_WHY,
        'admin-rss' => self::FEED_WHY,
        'admin-wxr' => self::FEED_WHY,
    ];

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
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

    /** Replaces the archive's file id and the times the export page prints by labels, so that a page is the same every time. */
    private function labelled(SiteResponse $response): SiteResponse
    {
        $state = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Portability\PortabilityJobs::class)->exportState();');
        $this->assertIsArray($state);
        $swap = static function (string $text) use ($state): string {
            if (is_string($state['fileId'] ?? null) && $state['fileId'] !== '') {
                $text = str_replace($state['fileId'], '{archive-id}', $text);
            }
            $text = preg_replace('/\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?/', '{time}', $text) ?? $text;
            $text = preg_replace('/\b(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)[a-z]*,? [A-Z][a-z]+ \d{1,2}(?:st|nd|rd|th)?,? \d{4}( at)? ?\d{1,2}:\d{2}( ?[AP]M)?/', '{time}', $text) ?? $text;
            $text = preg_replace('/\b[A-Z][a-z]{2} \d{1,2}, \d{4} \d{1,2}:\d{2} ?[ap]m\b/i', '{time}', $text) ?? $text;

            return $text;
        };

        return new SiteResponse($response->status, array_map(static fn ($v): string => $swap((string) $v), $response->headers), $swap($response->body), array_map($swap, $response->lines));
    }

    /** Waits (at most a minute) for the export that runs after the answer to end: its archive is recorded and the flag is cleared. */
    private function waitForTheArchive(): void
    {
        $until = microtime(true) + 60;
        do {
            $state = $this->runInSite('return \Idno\Core\Idno::container()->get(\Idno\Portability\PortabilityJobs::class)->exportState();');
            if (is_array($state) && !$state['inProgress'] && !empty($state['fileId'])) {
                return;
            }
            usleep(300000);
        } while (microtime(true) < $until);
        $this->fail('the archive was not made within a minute');
    }

    private function queuedMessages(): int
    {
        return (int) $this->runInSite('return (int) \Idno\Core\Idno::site()->db()->getClient()->query("select count(*) from idno_messages")->fetchColumn();');
    }

    /** One start of the full archive, as the administrator's browser makes it: the form's token, no fields. */
    private function start(string $case, ?string $server = null): SiteResponse
    {
        $headers = $this->asViewer('admin');
        $token = $this->tokenOf('admin');
        $client = $server === null ? $this->site() : new HttpSiteClient($server);
        $answer = $client->request('POST', '/admin/export/generate/', $headers, ['__bTk' => $token]);
        $answer = $server === null ? $answer : $this->rebased($answer, $server);
        $this->assertRecordedAnswer(self::GROUP, $case, $answer);

        return $answer;
    }

    /**
     * One download, held to what the legacy page answered but for what changed on purpose: `nosniff` is sent. The answer is made into what the legacy page
     * would have sent (the header taken off) and compared with the recording.
     *
     * @param array<string, string> $fields
     */
    private function download(string $case, string $path, string $viewer, array $fields = []): void
    {
        $answer = $this->site()->request('POST', $path, $this->asViewer($viewer), ['__bTk' => $this->tokenOf($viewer)] + $fields);
        $this->assertSame(200, $answer->status, $case);
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'), $case);
        $headers = array_filter($answer->headers, static fn ($name): bool => strcasecmp((string) $name, 'x-content-type-options') !== 0, ARRAY_FILTER_USE_KEY);
        $lines = array_values(array_filter($answer->lines, static fn (string $line): bool => stripos($line, 'x-content-type-options:') !== 0));
        $legacy = new SiteResponse($answer->status, $headers, $answer->body, $lines);
        $recorded = (string) file_get_contents(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt');
        // (and for the label of an event's time zone, which is now in sentence case: the feed prints the event's page)
        $this->assertSame($recorded, str_replace('Time zone:', 'Time Zone:', self::normalise($legacy, $this->baseUrl())), $case . ': what the legacy page answered, but for `nosniff`');
    }

    private function scenario(): void
    {
        $this->seedPermalinkContent();

        // the four downloads: the member's (Bob's own posts) and the administrator's (every member's), with the box for private posts ticked and not
        $this->download('account-rss', '/account/export/rss/', 'owner');
        $this->download('account-rss-allposts', '/account/export/rss/', 'owner', ['allposts' => '1']);
        $this->download('account-wxr', '/account/export/wxr/', 'owner');
        $this->download('admin-rss', '/admin/export/rss/', 'admin');
        $this->download('admin-wxr', '/admin/export/wxr/', 'admin');

        // the start address answers a GET with the redirect to the export page
        $this->record('generate-get', 'GET', '/admin/export/generate/', [], 'admin');

        // the archive, with the synchronous queue: the redirect is the answer, the archive is made after it, and the export page then offers it
        $this->start('generate-start-sync');
        $this->waitForTheArchive();
        $this->record('generate-start-sync-next', 'GET', '/admin/export/', [], 'admin', null, fn (SiteResponse $r): SiteResponse => $this->labelled($r));
        $this->assertNotEmpty(RecordingMailTransport::drain(), 'the administrator is mailed when the archive is made');

        // the archive, with the asynchronous queue: the same redirect, and the job waits for a worker, which this test never runs
        $queued = $this->startExtraServer(['IDNO_EVENT_QUEUE' => 'AsynchronousQueue']);
        $before = $this->queuedMessages();
        $this->start('generate-start-queued', $queued);
        $this->assertSame($before + 1, $this->queuedMessages(), 'the export is queued for the worker');
        $this->record('generate-start-queued-next', 'GET', '/admin/export/', [], 'admin', null, fn (SiteResponse $r): SiteResponse => $this->labelled($r));

        // a second start while one is running is refused with a message, and queues nothing
        $this->start('generate-while-running', $queued);
        $this->assertSame($before + 1, $this->queuedMessages(), 'a second export is not queued while one is running');
        $this->record('generate-while-running-next', 'GET', '/admin/export/', [], 'admin', null, fn (SiteResponse $r): SiteResponse => $this->labelled($r));
    }

    /**
     * Starting an archive changes the site, so a capture that is verified records each case on a site of its own: the scenario is run once, and when a
     * capture is verified a second time on a fresh site.
     */
    public function testEachExportPageAndFeedIsRecorded(): void
    {
        $this->scenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
    }
}
