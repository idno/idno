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

    /** The answers the controllers give differently from the legacy pages, on purpose, each with why. */
    private const CHANGED = [];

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

    private function scenario(): void
    {
        $this->seedPermalinkContent();

        // the four downloads: the member's (Bob's own posts) and the administrator's (every member's), with the box for private posts ticked and not
        $token = $this->tokenOf('owner');
        $this->record('account-rss', 'POST', '/account/export/rss/', [], 'owner', ['__bTk' => $token]);
        $this->record('account-rss-allposts', 'POST', '/account/export/rss/', [], 'owner', ['__bTk' => $token, 'allposts' => '1']);
        $this->record('account-wxr', 'POST', '/account/export/wxr/', [], 'owner', ['__bTk' => $token]);
        $token = $this->tokenOf('admin');
        $this->record('admin-rss', 'POST', '/admin/export/rss/', [], 'admin', ['__bTk' => $token]);
        $this->record('admin-wxr', 'POST', '/admin/export/wxr/', [], 'admin', ['__bTk' => $token]);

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
