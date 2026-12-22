<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the administrator's information pages do that the matrix does not hold (`SettingsPagesMatrixTest` holds who is let in, the headers and a hash
 * of the page): the statistics the page draws and a script asks for, what the welcome page asks of other sites, and the diagnostics report an
 * administrator pastes into a support thread. The answers are `Tests/Characterisation/fixtures/answers/admin-info/`, kept as the status, the headers
 * and the page's `<main>` (`RECORD_MAIN_ONLY`); each case is a literal, in the call. The viewer is `admin` (Ada).
 *
 * The site holds secrets in its stored settings (`SECRETS`), so that what the diagnostics report prints of them can be checked: the report itself is
 * never recorded (it names the machine).
 */
final class AdminInfoAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const SHARED_SITE = true;

    protected const GROUP = 'admin-info';

    protected const RECORD_MAIN_ONLY = true;

    /** Secrets stored in the settings of the site this test serves: what each is, and its value. */
    private const SECRETS = [
        'the stored mail password' => 'stored-mail-secret-4f1c9e',
        'the password of a database address' => 'url-password-8c2f51',
        'the site secret' => 'site-secret-3d9a77e1',
    ];

    private const XHR_WHY = 'an XHR GET gets the headers of the same request that is not XHR (the legacy router sent its own: a second Cache-Control line and a date in 1997), and the JSON is not sniffed; the body is what it was';

    /**
     * The cases the page that replaced the legacy one answers differently ON PURPOSE, with why: the recording is the legacy page's and is kept as it was,
     * and a test asserts what the page answers now.
     */
    private const CHANGED = [
        'statistics-report-xhr-admin' => self::XHR_WHY,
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

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
        $seeded = $this->runInSite(<<<'PHP'
        $config = \Idno\Core\Idno::site()->config();
        $config->smtp_username = 'mailer-account';
        $config->smtp_password = 'stored-mail-secret-4f1c9e';
        $config->site_secret = 'site-secret-3d9a77e1';
        $config->external_database_address = 'mysql://dbuser:url-password-8c2f51@db.example/idno';
        $config->save();

        return true;
        PHP);
        $this->assertTrue($seeded);
        // the administrator's API key is made now, so that asking for it later changes nothing
        $this->storedKeyOf('ada');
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

    /** The body of a recording: what follows its headers. */
    private function recordedBody(string $case): string
    {
        $recorded = (string) file_get_contents(self::recordedAnswersDirectory() . '/' . self::GROUP . '/' . $case . '.txt');

        return explode("\n\n", $recorded, 2)[1];
    }

    /** The statistics page draws the report asked for as a tab (what the matrix hashes as `env`: the counts are the site's). */
    public function testTheStatisticsPageDrawsTheReportAskedFor(): void
    {
        $this->record('statistics-report-admin', 'GET', '/admin/statistics/?report=Basic', [], 'admin');
        $this->addToAssertionCount(1);
    }

    /**
     * An XHR GET of the statistics gets the headers of the same request that is not XHR, and the JSON it always gave, which a browser is told not to
     * sniff. Catches: a script that reads the statistics being sent the legacy router's second Cache-Control line, or an HTML page where it asked for JSON.
     */
    public function testAnXhrRequestForTheStatisticsGetsTheHeadersOfThePlainRequestAndTheJson(): void
    {
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->record('statistics-report-xhr-admin', 'GET', '/admin/statistics/?report=Basic', $xhr, 'admin', null, self::withoutLastModified(...));
        $answer = $this->site()->request('GET', '/admin/statistics/?report=Basic', $this->asViewer('admin', $xhr));
        $plain = $this->site()->request('GET', '/admin/statistics/?report=Basic', $this->asViewer('admin'));

        $this->assertSame(200, $answer->status);
        $this->assertStringStartsWith('application/json', (string) $answer->header('Content-Type'));
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'));
        foreach (['Cache-Control', 'Pragma', 'Expires', 'Vary'] as $name) {
            $this->assertSame($plain->lines($name), $answer->lines($name), $name . ' is the plain request\'s');
        }
        $this->assertCount(1, $answer->lines('Cache-Control'));
        $this->assertSame($this->recordedBody('statistics-report-xhr-admin'), $answer->body, 'the body is what it was');
    }

    /**
     * A report name that is no report (typed, or in a link) is the site's 404 page. Catches: a bad parameter being logged as a failure of the site and
     * mailed to its administrator, or answered with a blank statistics page.
     */
    public function testAReportNothingAnswersToIsTheNotFoundPage(): void
    {
        foreach (['/admin/statistics/?report=NoSuchReport', '/admin/statistics/?report=NoSuchReport&_t=json'] as $path) {
            $from = $this->logOffset();
            $answer = $this->site()->request('GET', $path, $this->asViewer('admin'));

            $this->assertSame(404, $answer->status, $path);
            if (!str_contains($path, '_t=json')) {
                $this->assertStringContainsString("couldn't find it", html_entity_decode($answer->body, ENT_QUOTES), $path);
            }
            $this->assertStringNotContainsString('critical', $this->logSince($from), $path . ': nothing is reported as a failure');
        }
    }

    /**
     * The page the person who installed the site lands on does not ask a third party for text, and nothing a third party says is put into the
     * administrator's session or page. The site refuses and logs any request to another site (the test client allows only its own origin).
     */
    public function testTheWelcomePageMakesNoRequestToAnotherSite(): void
    {
        $from = $this->logOffset();

        $answer = $this->site()->request('GET', '/admin/welcome/', $this->asViewer('admin'));

        $this->assertSame(200, $answer->status);
        $this->assertDoesNotMatchRegularExpression('/Webservice request failed|No network in tests/', $this->logSince($from), 'Finishing the installation must not contact any other site.');
    }

    /**
     * The report is plain text that a browser is told not to sniff and that is never cached, by the page's own lines. Catches: a diagnostics report, which
     * holds the running configuration, left in a shared cache, or served as a type a browser may run.
     */
    public function testTheDiagnosticsReportIsPlainTextThatIsNeitherSniffedNorCached(): void
    {
        $answer = $this->site()->request('GET', '/admin/diagnostics/', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']));

        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('Idno Diagnostics', $answer->body);
        $this->assertSame('text/plain; charset=utf-8', $answer->header('Content-Type'));
        $this->assertSame('nosniff', $answer->header('X-Content-Type-Options'));
        $this->assertSame(['no-store, no-cache, must-revalidate, max-age=0'], $answer->lines('Cache-Control'));
        $this->assertSame(['no-cache'], $answer->lines('Pragma'));
    }

    /** A catalogue in `qaa`, a locale nothing ships, with one sentence of the diagnostics (`Tests\Fixtures\TestCatalogue`). */
    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_TRANSLATIONS' => json_encode(['qaa' => ['Your site doesn\'t seem to be loaded over HTTPS. We strongly recommend using HTTPS to make your site secure and protect your privacy.' => 'QAA-NOT-HTTPS']], JSON_THROW_ON_ERROR)];
    }

    /**
     * Catches: the plain-text diagnostics report, which an administrator pastes to whoever helps with the site, turning into the site's language
     * (and so unreadable to them) on a translated site, while the page a person reads is translated.
     */
    public function testThePastedDiagnosticsReportStaysEnglishOnATranslatedSite(): void
    {
        $page = $this->site()->request('GET', '/admin/diagnostics/', $this->asViewer('admin', ['Accept-Language' => 'qaa']));
        $report = $this->site()->request('GET', '/admin/diagnostics/', $this->asViewer('admin', ['Accept-Language' => 'qaa', 'X-Requested-With' => 'XMLHttpRequest']));

        $this->assertStringContainsString('>QAA-NOT-HTTPS<', $page->body, 'the page is in the language of the request');
        $this->assertSame(200, $report->status);
        $this->assertSame('text/plain; charset=utf-8', $report->header('Content-Type'), 'the pasted report is the plain-text one, not the page');
        // (the report also prints the server's variables, which hold the catalogue: only the line of the check is looked at)
        $this->assertStringNotContainsString(' - QAA-NOT-HTTPS', $report->body);
    }

    /** @return list<string> every spelling a secret may be printed in: as it is, URL-encoded, escaped for JSON, and in base64 */
    private static function spellings(string $secret): array
    {
        return array_values(array_unique([$secret, rawurlencode($secret), urlencode($secret), trim((string) json_encode($secret, JSON_UNESCAPED_SLASHES), '"'), trim((string) json_encode($secret), '"'), base64_encode($secret)]));
    }

    /**
     * The report an administrator pastes into a support thread holds no secret in any form. Each catches a leak the report once had or could have:
     * the stored mail password and the site secret (the settings dump), the password inside a database address (a value that is no secret by its name),
     * the administrator's session id (the cookie in the server's variables) and their form token (the session dump). The
     * stored settings are shown with the secret marked, so a person can tell it is set.
     */
    public function testTheDiagnosticsReportRedactsEverySecretInEveryForm(): void
    {
        $headers = $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']);
        $report = $this->site()->request('GET', '/admin/diagnostics/', $headers)->body;

        $this->assertStringContainsString('Running config:', $report);
        $this->assertStringContainsString('smtp_password', $report, 'the setting is named, so a person can tell it is set');
        $this->assertStringContainsString('$_SESSION:', $report);
        $this->assertStringContainsString('$_SERVER:', $report);
        $cookie = (string) ($headers['Cookie'] ?? '');
        $secrets = self::SECRETS + [
            'the administrator\'s session id' => substr($cookie, (int) strpos($cookie, '=') + 1),
            'the administrator\'s form token' => $this->tokenOf('admin'),
        ];
        foreach ($secrets as $what => $secret) {
            $this->assertGreaterThan(8, strlen($secret), $what . ' is seeded');
            foreach (self::spellings($secret) as $spelling) {
                $this->assertStringNotContainsString($spelling, $report, $what . ' is in the report as ' . $spelling);
            }
        }
        $this->assertStringContainsString('db.example', $report, 'a database address keeps its host, and loses its user and password');
    }
    /**
     * The report holds no credential that travels with the request or the environment: a Basic or Bearer `Authorization`, an API key header, the
     * an `X-` header with a key, and the tokens and codes in the query string, the request address and the referrer (a reset link's `code`, an `access_token`).
     * Each is shown to be in the report's input by what the report says of it (the variable is named and marked, the parameter is named and marked), so
     * the check can fail. Catches: a report pasted into a support thread carrying a way into the account.
     */
    public function testTheDiagnosticsReportRedactsCredentialsOfTheRequestAndTheEnvironment(): void
    {
        $server = $this->site();
        $seeds = ['seed-basic-pw-9140', 'seed-query-token-3377', 'seed-query-code-4488', 'seed-referrer-code-5599', 'seed-referrer-form-6600', 'seed-api-key-7711'];
        $headers = $this->asViewer('admin', [
            'X-Requested-With' => 'XMLHttpRequest',
            'Authorization' => 'Basic ' . base64_encode('someone:seed-basic-pw-9140'),
            'X-Idno-Api-Key' => 'seed-api-key-7711',
            'Referer' => 'https://site.example/reset?code=seed-referrer-code-5599&__bTk=seed-referrer-form-6600&page=2',
        ]);

        $report = $server->request('GET', '/admin/diagnostics/?access_token=seed-query-token-3377&code=seed-query-code-4488&page=1', $headers)->body;

        $this->assertStringContainsString('Idno Diagnostics', $report);
        foreach ($seeds as $seed) {
            foreach (self::spellings($seed) as $spelling) {
                $this->assertStringNotContainsString($spelling, $report, $seed . ' is in the report as ' . $spelling);
            }
        }
        foreach (['"HTTP_AUTHORIZATION": "** REDACTED **"', '"HTTP_X_IDNO_API_KEY": "** REDACTED **"', 'access_token=[redacted]', 'code=[redacted]', '__bTk=[redacted]'] as $shown) {
            $this->assertStringContainsString($shown, $report, 'the input is in the report, marked: ' . $shown);
        }
        $this->assertStringContainsString('page=1', $report, 'what is no secret is kept');
    }
}
