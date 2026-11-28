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
use Tests\Unit\Http\Page\FixedAddresses;
use Tests\Unit\Http\Page\RecordingMessages;

require_once dirname(__DIR__) . '/Discovery/DiscoveryDoubles.php';

/**
 * The administration information pages on a double of what they ask the site and a real renderer over a recording drawer.
 */
final class AdminPagesTest extends TestCase
{
    private RecordingDrawer $drawer;

    private FakeAdministration $site;

    private RecordingMessages $messages;

    private function pages(): AdminPages
    {
        $this->drawer = DiscoveryDoubles::drawer();
        $this->site = new FakeAdministration();
        $this->messages = new RecordingMessages();

        return new AdminPages(DiscoveryDoubles::renderer($this->drawer), $this->site, new DiagnosticsChecks($this->site), new class implements \Idno\Templating\TemplateTranslation {
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        }, $this->messages, new FixedAddresses());
    }

    /** @param array<string, mixed> $fields */
    private static function posted(string $uri, array $fields): PageContext
    {
        // the request is the one an attacker could send: it carries an address, a host and a path as fields and in the headers
        $request = Request::create($uri, 'POST', $fields, [], [], ['HTTP_HOST' => 'elsewhere.example', 'HTTP_REFERER' => 'https://elsewhere.example/admin/']);

        return new PageContext($request, new SitePage('Idno\Pages\Admin\Home', settingsPage: true, methods: ['POST']));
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
    // Catches: a settings form that sends the administrator to the host a request named, or that sets the site's address, host or path from the request
    public function testTheSiteSettingsReadOnlyTheFormsFieldsAndReturnToTheConfiguredAddress(): void
    {
        $pages = $this->pages();

        $response = $pages->saveHome(self::posted('/admin/', ['title' => 'A Title', 'url' => 'https://elsewhere.example/', 'host' => 'elsewhere.example', 'path' => '/tmp/x', 'Location' => 'https://elsewhere.example/']));

        $this->assertSame('https://example.com/admin/', $response->headers->get('Location'));
        $this->assertSame(
            ['title', 'homepagetitle', 'hub', 'open_registration', 'walled_garden', 'show_privacy', 'indieweb_citation', 'indieweb_reference', 'user_avatar_favicons', 'share_backup_url', 'single_user'],
            array_keys($this->site->saved),
            'the form\'s settings, in the order the page has always set them: no address, host or path among them'
        );
    }

    // Catches: a name or summary left empty wiping the site's, a box left out not turning its setting off, and a page size of nothing or less being stored
    public function testAnEmptyNameAndSummaryAndANumberThatIsNoCountKeepWhatTheSiteHasAndAnUntickedBoxIsOff(): void
    {
        $pages = $this->pages();

        $pages->saveHome(self::posted('/admin/', ['title' => '', 'description' => '', 'items_per_page' => '-5', 'homepagetitle' => '  Home  ', 'single_user' => 'true', 'open_registration' => 'yes']));

        $this->assertArrayNotHasKey('title', $this->site->saved);
        $this->assertArrayNotHasKey('description', $this->site->saved);
        $this->assertArrayNotHasKey('items_per_page', $this->site->saved);
        $this->assertSame('Home', $this->site->saved['homepagetitle']);
        $this->assertTrue($this->site->saved['single_user']);
        $this->assertFalse($this->site->saved['open_registration'], 'only `true` ticks a box');
        $this->assertFalse($this->site->saved['show_privacy']);
    }

    // Catches: a field sent as an array (`title[]=x`) being stored as an array, or a page size of `[]` being read as one
    public function testAFieldSentAsAnArrayIsAnEmptyField(): void
    {
        $pages = $this->pages();

        $pages->saveHome(self::posted('/admin/', ['title' => ['x'], 'hub' => ['y'], 'items_per_page' => ['z'], 'single_user' => ['true']]));

        $this->assertArrayNotHasKey('title', $this->site->saved);
        $this->assertSame('', $this->site->saved['hub']);
        $this->assertArrayNotHasKey('items_per_page', $this->site->saved);
        $this->assertFalse($this->site->saved['single_user']);
    }

    /** @return array<string, array{bool, bool, bool, bool}> may be made private, is private, ticked, the setting saved */
    public static function privacyCases(): array
    {
        return [
            'a site that may be made private, ticked' => [true, false, true, true],
            'a site that may be made private, not ticked' => [true, true, false, false],
            'a site that may not, ticked: it is not made private' => [false, false, true, false],
            'a site that may not, not ticked' => [false, false, false, false],
            'a private site that may not be made so, left ticked: it stays private' => [false, true, true, true],
            'a private site that may not be made so, unticked: it is opened' => [false, true, false, false],
        ];
    }

    // Catches: a plugin that limits the site's privacy making the site private anyway, or any save opening a private site whose box is still ticked
    /** @dataProvider privacyCases */
    public function testThePrivacyBoxIsSavedOnlyWhereTheSiteMayBeMadePrivate(bool $may, bool $private, bool $ticked, bool $saved): void
    {
        $pages = $this->pages();
        $this->site->mayBePrivate = $may;
        $this->site->private = $private;

        $pages->saveHome(self::posted('/admin/', $ticked ? ['walled_garden' => 'true'] : []));

        $this->assertSame($saved, $this->site->saved['walled_garden']);
    }

    // Catches: a save that fails being answered as if it had worked
    public function testASaveTheSiteRefusesIsSaidSo(): void
    {
        $pages = $this->pages();
        $this->site->saves = false;

        $pages->saveHome(self::posted('/admin/', ['title' => 'x']));

        $this->assertSame([['Your settings could not be saved.', 'alert-danger']], $this->messages->messages);
    }

    // Catches: the home page settings being stored with a name that is no content type, a class name, a nested list or a repeat, or in another order
    public function testTheHomePageKeepsTheContentTypesTheSiteHasEachOnceInTheOrderPosted(): void
    {
        $pages = $this->pages();
        $this->site->names = ['photos', 'posts', 'statusupdates'];

        $response = $pages->saveHomepage(self::posted('/admin/homepage/', ['default_feed_content' => ['posts', 'no-such-type', 'photos', 'posts', 'Idno\\Entities\\User', ['photos']]]));

        $this->assertSame(['posts', 'photos'], $this->site->homepageSaved);
        $this->assertSame('https://example.com/admin/homepage/', $response->headers->get('Location'));
        $this->assertSame([['The default homepage content types were saved.', 'alert-info']], $this->messages->messages);
    }

    // Catches: nothing the site has, or a field that is not a list, being stored as a choice that lists no content type at all
    public function testNoChoiceIsStoredAsFalseSoTheHomePageListsEveryType(): void
    {
        foreach ([['default_feed_content' => 'photos'], ['default_feed_content' => ['nothing']], ['default_feed_content' => []], []] as $fields) {
            $pages = $this->pages();
            $this->site->names = ['photos'];
            $this->site->homepageSaved = ['not saved yet'];

            $pages->saveHomepage(self::posted('/admin/homepage/', $fields));

            $this->assertFalse($this->site->homepageSaved, json_encode($fields));
        }
    }

    // Catches: a home page settings form that shows every type as turned off while the home page lists every one
    public function testTheHomePageFormShowsEveryTypeOnWhileNoneIsChosen(): void
    {
        $pages = $this->pages();
        $this->site->classes = ['Idno\\Entities\\Status', 'Idno\\Entities\\Photo'];
        $this->site->homepageClasses = [];

        $pages->homepage(self::context('/admin/homepage/'));
        $this->assertSame(['Idno\\Entities\\Status', 'Idno\\Entities\\Photo'], $this->drawer->templates[0][1]['default_content_types']);

        $this->site->homepageClasses = ['Idno\\Entities\\Photo'];
        $pages->homepage(self::context('/admin/homepage/'));
        $this->assertSame(['Idno\\Entities\\Photo'], $this->drawer->templates[1][1]['default_content_types']);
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

    public bool $mayBePrivate = true;

    public bool $private = false;

    public bool $saves = true;

    /** @var array<string, string|int|bool> */
    public array $saved = [];

    /** @var list<string> */
    public array $names = [];

    /** @var list<string> */
    public array $classes = [];

    /** @var list<string> */
    public array $homepageClasses = [];

    /** @var list<string>|false */
    public array|false $homepageSaved = false;

    public function canMakeSitePrivate(): bool
    {
        return $this->mayBePrivate;
    }

    public function isSitePrivate(): bool
    {
        return $this->private;
    }

    public function saveSiteSettings(array $settings): bool
    {
        $this->saved = $settings;

        return $this->saves;
    }

    public function contentTypes(): array
    {
        return [];
    }

    public function registeredContentTypeClasses(): array
    {
        return $this->classes;
    }

    public function registeredContentTypeNames(): array
    {
        return $this->names;
    }

    public function homepageContentTypeClasses(): array
    {
        return $this->homepageClasses;
    }

    public function saveHomepageContentTypes(array|false $names): bool
    {
        $this->homepageSaved = $names;

        return true;
    }

    public function version(): string
    {
        return '2.0.0+1';
    }
}
