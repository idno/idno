<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the administrator's information pages do that the matrix does not hold (`SettingsPagesMatrixTest` holds who is let in and what the page
 * looks like): the statistics a script asks for, the welcome page's links, and the diagnostics report an administrator pastes into a support thread.
 * The answers are `Tests/Characterisation/fixtures/answers/admin-info/`, kept as the status, the headers and the page's `<main>` (`RECORD_MAIN_ONLY`);
 * each case is a literal, in the call. The viewer is `admin` (Ada).
 *
 * The site holds a stored mail password (`STORED_SECRET`), so that what the diagnostics report prints of the stored settings can be checked: the
 * report is never recorded (it names the machine), only its headers are.
 */
final class AdminInfoAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const SHARED_SITE = true;

    protected const GROUP = 'admin-info';

    protected const RECORD_MAIN_ONLY = true;

    /** A mail password that is stored in the settings of the site this test serves. */
    private const STORED_SECRET = 'stored-mail-secret-4f1c9e';

    private const XHR_WHY = 'an XHR GET gets the headers of the same request that is not XHR (the legacy router sent its own: a second Cache-Control line and a date in 1997); the body is what it was';

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recordings are the legacy page's and are kept as they
     * were, and a test asserts what the page answers now.
     */
    private const CHANGED = [
        'statistics-xhr-admin' => self::XHR_WHY,
        'statistics-report-xhr-admin' => self::XHR_WHY,
        'diagnostics-xhr-admin' => 'the report is plain text, not JSON, and its caching lines are the page\'s own, no-cache lines the page asks for (the legacy router added a second Cache-Control line)',
        'statistics-report-unknown-admin' => 'the failure page of an address under /admin is drawn in the administration shell (a legacy page\'s error was drawn in the account shell: it was drawn after the request had left the stack)',
    ];

    /** What a recording holds of a diagnostics report: the report itself names the machine and the date. */
    private const REPORT_STAND_IN = '(the diagnostics report)';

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

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
        $seeded = $this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $config->smtp_username = 'mailer-account';
        $config->smtp_password = 'stored-mail-secret-4f1c9e';
        $config->save();

        return true;
        PHP);
        $this->assertTrue($seeded);
    }

    /** The answer with its body replaced, and a `Content-Length` that was the body's length the stand-in's. */
    private static function withBody(SiteResponse $r, string $body): SiteResponse
    {
        $lines = [];
        foreach ($r->lines as $line) {
            if (str_starts_with(strtolower($line), 'content-length:') && trim(substr($line, 15)) === (string) strlen($r->body)) {
                $line = 'Content-Length: ' . strlen($body);
            }
            $lines[] = $line;
        }
        $headers = $r->headers;
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'content-length' && (string) $value === (string) strlen($r->body)) {
                $headers[$name] = (string) strlen($body);
            }
        }

        return new SiteResponse($r->status, $headers, $body, $lines);
    }

    /** The answer without its `Last-Modified`: the legacy router's lines for an XHR request hold the time of the request. */
    private static function withoutLastModified(SiteResponse $r): SiteResponse
    {
        return new SiteResponse(
            $r->status,
            array_filter($r->headers, static fn ($name): bool => strcasecmp((string) $name, 'last-modified') !== 0, ARRAY_FILTER_USE_KEY),
            $r->body,
            array_values(array_filter($r->lines, static fn (string $line): bool => !str_starts_with(strtolower($line), 'last-modified:')))
        );
    }

    /** The error page without its technical details: they hold the server's paths and a stack trace. */
    private static function withoutTechnicalDetails(SiteResponse $r): SiteResponse
    {
        $body = (string) preg_replace('~(<div id="details"[^>]*>\s*)<pre>.*?</pre>~s', '$1<pre>(the exception and its trace)</pre>', $r->body);

        return self::withBody($r, $body);
    }

    /** The statistics a script asks for: JSON, whatever the report. */
    public function testTheStatisticsAnswerAScriptsRequestAsJson(): void
    {
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->record('statistics-xhr-admin', 'GET', '/admin/statistics/', $xhr, 'admin', null, self::withoutLastModified(...));
        $this->record('statistics-report-xhr-admin', 'GET', '/admin/statistics/?report=Basic', $xhr, 'admin', null, self::withoutLastModified(...));
        $this->addToAssertionCount(1);
    }

    /** A named report draws its tab; a report nothing answers to is a failure the visitor is told in words (and the administrator is mailed). */
    public function testTheStatisticsPageDrawsTheReportAskedFor(): void
    {
        $this->record('statistics-report-admin', 'GET', '/admin/statistics/?report=Basic', [], 'admin');
        $this->record('statistics-report-unknown-admin', 'GET', '/admin/statistics/?report=NoSuchReport', [], 'admin', null, self::withoutTechnicalDetails(...));
        $this->addToAssertionCount(1);
    }

    /** The links of the page the person who installed the site lands on: the first thing to write, and whether mail and the queue are set up. */
    public function testTheWelcomePageForTheAdministratorWhenTheQueueIsOff(): void
    {
        $this->record('welcome-admin-queue-off', 'GET', '/admin/welcome/', [], 'admin');
        $this->addToAssertionCount(1);
    }

    /** The report's headers are recorded and its body is not: a script's request for the report is plain text that is never cached. */
    public function testTheDiagnosticsReportIsPlainTextThatIsNeverCached(): void
    {
        $answer = $this->site()->request('GET', '/admin/diagnostics/', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']));
        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('Idno Diagnostics', $answer->body);
        $this->record('diagnostics-xhr-admin', 'GET', '/admin/diagnostics/', ['X-Requested-With' => 'XMLHttpRequest'], 'admin', null, static fn (SiteResponse $r): SiteResponse => self::withBody(self::withoutLastModified($r), self::REPORT_STAND_IN));
    }

    /**
     * Catches: a stored mail password in the report an administrator pastes into a support thread (it asks them to be careful, and a password in it is
     * one thing more to be careful about). The stored settings are shown with their secrets marked, the session and the server's variables likewise,
     * and neither the administrator's session id nor their form token is in it.
     */
    public function testTheDiagnosticsReportRedactsTheStoredMailPassword(): void
    {
        $headers = $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']);
        $report = $this->site()->request('GET', '/admin/diagnostics/', $headers)->body;

        $this->assertStringContainsString('Running config:', $report);
        $this->assertStringContainsString('smtp_password', $report, 'the setting is named, so a person can tell it is set');
        $this->assertStringNotContainsString(self::STORED_SECRET, $report);
        $this->assertStringContainsString('$_SESSION:', $report);
        $this->assertStringContainsString('$_SERVER:', $report);
        $cookie = (string) ($headers['Cookie'] ?? '');
        $sessionId = substr($cookie, (int) strpos($cookie, '=') + 1);
        $this->assertGreaterThan(16, strlen($sessionId));
        $this->assertStringNotContainsString($sessionId, $report, 'the administrator\'s session id is not in the report');
        $this->assertStringNotContainsString($this->tokenOf('admin'), $report, 'the administrator\'s form token is not in the report');
    }

    /** The body of a recording: what follows its headers. */
    private function recordedBody(string $case): string
    {
        $recorded = (string) file_get_contents(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt');

        return explode("\n\n", $recorded, 2)[1];
    }

    /**
     * An XHR GET of the statistics gets the headers of the same request that is not XHR, and the JSON it always gave. Catches: a script that reads the
     * statistics being sent the legacy router's second Cache-Control line, or an HTML page where it asked for JSON.
     */
    public function testAnXhrRequestForTheStatisticsGetsTheHeadersOfThePlainRequestAndTheJson(): void
    {
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        foreach (['statistics-xhr-admin' => '/admin/statistics/', 'statistics-report-xhr-admin' => '/admin/statistics/?report=Basic'] as $case => $path) {
            $answer = $this->site()->request('GET', $path, $this->asViewer('admin', $xhr));
            $plain = $this->site()->request('GET', $path, $this->asViewer('admin'));

            $this->assertSame(200, $answer->status, $case);
            $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'), $case);
            foreach (['Cache-Control', 'Pragma', 'Expires', 'Vary'] as $name) {
                $this->assertSame($plain->lines($name), $answer->lines($name), $case . ': ' . $name . ' is the plain request\'s');
            }
            $this->assertCount(1, $answer->lines('Cache-Control'), $case);
            $this->assertSame($this->recordedBody($case), $answer->body, $case . ': the body is what it was');
        }
    }

    /**
     * The report is plain text and is never cached, by the page's own lines. Catches: a diagnostics report, which holds the running configuration, left
     * in a shared cache, or served as a type a browser may run.
     */
    public function testTheDiagnosticsReportIsPlainTextWithNoCachingLines(): void
    {
        $answer = $this->site()->request('GET', '/admin/diagnostics/', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']));

        $this->assertSame(200, $answer->status);
        $this->assertSame('text/plain; charset=utf-8', $answer->header('Content-Type'));
        $this->assertSame(['no-store, no-cache, must-revalidate, max-age=0'], $answer->lines('Cache-Control'));
        $this->assertSame(['no-cache'], $answer->lines('Pragma'));
    }

    /**
     * A report nothing answers to is the site's 500 page in the administration shell, with the message the legacy page gave and nothing of the
     * exception's trace for the page's visitors: the recorded page, but for its shell's names.
     */
    public function testAReportNothingAnswersToIsTheFailurePageOfTheAdministrationShell(): void
    {
        $answer = $this->site()->request('GET', '/admin/statistics/?report=NoSuchReport', $this->asViewer('admin'));

        $this->assertSame(500, $answer->status);
        $this->assertStringContainsString('— Admin</title>', $answer->body);
        $this->assertStringContainsString('Something went wrong, either no statistics were returned', $answer->body);
        $recorded = $this->recordedBody('statistics-report-unknown-admin');
        $this->assertStringContainsString('Something went wrong, either no statistics were returned', $recorded);
        $now = explode("\n\n", self::normalise(self::withoutTechnicalDetails($answer), $this->baseUrl()), 2)[1];
        $this->assertSame(
            str_replace(['— Account</title>', 'idno-account-main', 'idno-account-content'], ['— Admin</title>', 'idno-admin-main', 'idno-admin-content'], $recorded),
            $now
        );
    }

    public function testEveryCaseThatDiffersOnPurposeIsARecordedCase(): void
    {
        foreach (self::CHANGED as $case => $why) {
            $this->assertNotSame('', $why, $case);
            $this->assertFileExists(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt', $case);
        }
    }
}
