<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\Admin\AdminPages;
use Idno\Http\Controller\Admin\DiagnosticsChecks;
use Idno\Http\Controller\Admin\SiteAdministration;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Tests\Unit\Http\Controller\Discovery\DiscoveryDoubles;
use Tests\Unit\Http\Controller\Discovery\RecordingDrawer;

require_once dirname(__DIR__) . '/Discovery/DiscoveryDoubles.php';

/**
 * The administration information pages on a double of what they ask the site and a real renderer over a recording drawer.
 */
final class AdminPagesTest extends TestCase
{
    private RecordingDrawer $drawer;

    private FakeAdministration $site;

    private function pages(): AdminPages
    {
        $this->drawer = DiscoveryDoubles::drawer();
        $this->site = new FakeAdministration();

        return new AdminPages(DiscoveryDoubles::renderer($this->drawer), $this->site, new DiagnosticsChecks($this->site), new class implements \Idno\Templating\TemplateTranslation {
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        });
    }

    private static function context(string $uri, bool $xhr = false): PageContext
    {
        $request = Request::create($uri, 'GET', [], [], [], ['HTTP_COOKIE' => 'PHPSESSID=the-session-id-of-the-administrator', 'HTTP_X_REQUESTED_WITH' => $xhr ? 'XMLHttpRequest' : '']);

        return new PageContext($request, new SitePage('Idno\Pages\Admin\Diagnostics', settingsPage: true));
    }

    // Catches: a stored mail password, the session's cookie or a form token in the report an administrator pastes into a support thread
    public function testTheDiagnosticsReportMarksEverySecretInTheConfigurationTheSessionAndTheServersVariables(): void
    {
        $pages = $this->pages();
        $this->site->configuration = ['config' => ['title' => 'A site', 'smtp_password' => 'the-mail-password'], 'ini_config' => ['dbpass' => 'the-database-password']];
        $this->site->session = ['user_uuid' => 'https://example.com/profile/ada', '_csrf' => ['idno' => 'the-form-token']];

        $response = $pages->diagnostics(self::context('/admin/diagnostics/', true));
        $report = (string) $response->getContent();

        $this->assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('A site', $report, 'what is no secret is shown');
        foreach (['the-mail-password', 'the-database-password', 'the-form-token', 'the-session-id-of-the-administrator'] as $secret) {
            $this->assertStringNotContainsString($secret, $report, $secret);
        }
        $this->assertSame([], $this->drawer->templates, 'the report is no variable of a page: a JSON request prints those');
    }

    // Catches: a plugin's `diagnostics/report` listener that never sees the finished text, or whose text is cut from the report
    public function testTheListenersOfTheReportHaveTheLastWordAndTheReportIsNeverCached(): void
    {
        $pages = $this->pages();
        $context = self::context('/admin/diagnostics/', true);

        $report = (string) $pages->diagnostics($context)->getContent();

        $this->assertStringEndsWith("\n(a plugin's lines)", $report);
        $this->assertSame(['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache'], $context->caching());
    }

    // Catches: the quick checks of the page being drawn as the report, or the report as a page
    public function testWithoutAScriptsRequestTheDiagnosticsAreThePageWithTheQuickChecks(): void
    {
        $pages = $this->pages();
        $this->site->packaged = false;

        $pages->diagnostics(self::context('/admin/diagnostics/'));

        $this->assertSame('admin/diagnostics', $this->drawer->templates[0][0]);
        $this->assertSame('Warning', $this->drawer->templates[0][1]['basics']['report']['package']['status']);
    }

    // Catches: the plain-text report, which holds the server's variables, being sniffed as something a browser runs
    public function testTheReportIsPlainTextThatABrowserIsToldNotToSniff(): void
    {
        $pages = $this->pages();

        $response = $pages->diagnostics(self::context('/admin/diagnostics/', true));

        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    // Catches: a script that asks for the statistics being sent a page, or an administrator who names no report being sent none
    public function testTheStatisticsAnswerAScriptsRequestWithTheJsonOfTheReport(): void
    {
        $pages = $this->pages();
        $this->site->statistics = ['Basic' => ['Users' => 3]];

        $response = $pages->statistics(self::context('/admin/statistics/?report=Basic', true));

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame('{"Basic":{"Users":3}}', $response->getContent());
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), 'JSON a script reads is not sniffed either');
        $this->assertSame(['Basic'], $this->site->reportsAsked);
    }

    // Catches: a report sent as an array (`report[]=x`) being passed to the listeners of `statistics/gather` as it is
    public function testAReportSentAsAnArrayIsNoReport(): void
    {
        $pages = $this->pages();
        $this->site->statistics = ['Basic' => []];

        $pages->statistics(self::context('/admin/statistics/?report[]=x', true));

        $this->assertSame([''], $this->site->reportsAsked);
    }

    // Catches: a report name that is no report (typed, or linked) being logged as a failure of the site and mailed to the administrator: it is a 404
    public function testAReportNothingAnswersToIsTheNotFoundPageAndNoFailure(): void
    {
        $pages = $this->pages();
        $this->site->statistics = [];

        $response = $pages->statistics(self::context('/admin/statistics/?report=NoSuchReport'));

        $this->assertSame(404, $response->getStatusCode());
    }

    // Catches: the welcome page's links being drawn from nothing (the first post to write, mail, the queue)
    public function testTheWelcomePageIsDrawnWithWhatTheSiteHasSetUp(): void
    {
        $pages = $this->pages();
        $this->site->compose = 'https://example.com/status/edit';
        $this->site->mail = true;

        $pages->welcome(self::context('/admin/welcome/'));

        $this->assertSame(['admin/welcome', ['compose_url' => 'https://example.com/status/edit', 'mail_is_set_up' => true, 'queue_is_on' => false]], $this->drawer->templates[0]);
    }
}

final class FakeAdministration implements SiteAdministration
{
    /** @var array{config: array<mixed>, ini_config: array<mixed>} */
    public array $configuration = ['config' => [], 'ini_config' => []];

    /** @var array<mixed> */
    public array $session = [];

    public bool $packaged = true;

    /** @var array<mixed> */
    public array $statistics = [];

    /** @var list<string> */
    public array $reportsAsked = [];

    public string $compose = '';

    public bool $mail = false;

    public function firstComposeUrl(): string
    {
        return $this->compose;
    }

    public function mailIsSetUp(): bool
    {
        return $this->mail;
    }

    public function queueIsAsynchronous(): bool
    {
        return false;
    }

    public function statistics(string $report): array
    {
        $this->reportsAsked[] = $report;

        return $this->statistics;
    }

    public function latestBuild(): ?string
    {
        return null;
    }

    public function build(): string
    {
        return '2026010100';
    }

    public function isPackaged(): bool
    {
        return $this->packaged;
    }

    public function isSecure(): bool
    {
        return true;
    }

    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public function isExtensionLoaded(string $extension): bool
    {
        return true;
    }

    public function configRecordCount(): int
    {
        return 1;
    }

    public function filesystem(): string
    {
        return '';
    }

    public function uploadFolder(): array
    {
        return ['configured' => false, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false];
    }

    public function filterBasics(array $basics): array
    {
        return $basics;
    }

    public function configurationForDiagnosticsReport(): array
    {
        return $this->configuration;
    }

    public function sessionForDiagnosticsReport(): array
    {
        return $this->session;
    }

    public function filterDiagnosticsReport(string $report): string
    {
        return $report . "(a plugin's lines)";
    }

    public function version(): string
    {
        return '2.0.0+1';
    }
}
