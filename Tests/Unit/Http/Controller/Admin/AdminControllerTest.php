<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Admin;

use Idno\Http\Controller\AdminController;
use Idno\Http\Controller\Admin\DiagnosticsChecks;
use Idno\Http\Controller\Admin\ReleaseCheck;
use Idno\Http\Controller\Admin\SiteAdministration;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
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
final class AdminControllerTest extends TestCase
{
    private RecordingDrawer $drawer;

    private FakeAdministration $site;

    private RecordingMessages $messages;

    /** @var list<string> the requests the version check made */
    private static array $versionRequests = [];

    /** @var list<string> what happened, in order: `release` (the session let go of) and `lookup` (the request to the project) */
    public static array $order = [];

    /** @var list<string> */
    private static array $versionAnswers = [];

    /** A version check on a client that answers what the test queues and records every request, over a cache of its own (nothing is kept between tests). */
    private static function release(): ReleaseCheck
    {
        self::$versionRequests = [];
        self::$order = [];
        $client = new MockHttpClient(static function (string $method, string $url): MockResponse {
            self::$versionRequests[] = $method . ' ' . $url;
            self::$order[] = 'lookup';

            return new MockResponse(array_shift(self::$versionAnswers) ?? '', ['http_code' => 200]);
        });
        $pool = new ArrayAdapter();

        return new ReleaseCheck(static fn () => $client, static fn () => $pool, static fn () => new NullLogger());
    }

    /**
     * Builds the administration pages over fresh doubles of the drawer, the site and the messages.
     *
     * @param array<string, mixed> $stored What the site's settings hold
     */
    private function pages(array $stored = []): AdminController
    {
        $this->drawer = DiscoveryDoubles::drawer();
        $this->site = new FakeAdministration();
        $this->messages = new RecordingMessages();

        return new AdminController(DiscoveryDoubles::renderer($this->drawer), $this->site, new DiagnosticsChecks($this->site, DiscoveryDoubles::translation()), new class implements \Idno\Templating\TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /**
             * Always English.
             */
            public function locale(): string
            {
                return 'en_US';
            }

            /**
             * Gives the text back as it is.
             */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        }, $this->messages, new FixedAddresses(), self::release(), self::settings($stored), new \Idno\Translation\SiteLanguages(dirname(__DIR__, 5)));
    }

    /**
     * The site settings holding what is given (nothing by default), with nothing set by the configuration file.
     *
     * @param array<string, mixed> $stored The settings by key
     */
    private static function settings(array $stored = []): \Idno\Config\SiteSettings
    {
        return new class ($stored) implements \Idno\Config\SiteSettings {
            /** @param array<string, mixed> $stored */
            public function __construct(private readonly array $stored)
            {
            }

            /**
             * Gives the stored value, or the default when the key is not stored.
             */
            public function get(string $key, mixed $default = null): mixed
            {
                return $this->stored[$key] ?? $default;
            }

            /**
             * Does not keep the value.
             */
            public function set(string $key, mixed $value): void
            {
            }

            /**
             * Says that no setting is fixed by the configuration file.
             */
            public function isOverridden(string $key): bool
            {
                return false;
            }

            /**
             * Does not store anything.
             */
            public function save(): void
            {
            }
        };
    }

    /**
     * A POST context of the kind an attacker could send: the fields, with another host and referrer.
     *
     * @param string $uri The address posted to
     * @param array<string, mixed> $fields The posted fields
     */
    private static function posted(string $uri, array $fields): PageContext
    {
        // the request is the one an attacker could send: it carries an address, a host and a path as fields and in the headers
        $request = Request::create($uri, 'POST', $fields, [], [], ['HTTP_HOST' => 'elsewhere.example', 'HTTP_REFERER' => 'https://elsewhere.example/admin/']);

        return new PageContext($request, new SitePage('Idno\Pages\Admin\Home', settingsPage: true, methods: ['POST']));
    }

    /**
     * A GET request context for the diagnostics page with a cookie holding a session id, as an administrator's request does; optionally made by script.
     *
     * @param string $uri The address requested
     * @param bool $xhr Whether the request is marked as made by a script (XMLHttpRequest)
     */
    private static function context(string $uri, bool $xhr = false): PageContext
    {
        $request = Request::create($uri, 'GET', [], [], [], ['HTTP_COOKIE' => 'theme=default; PHPSESSID=the-session-id-of-the-administrator', 'HTTP_X_REQUESTED_WITH' => $xhr ? 'XMLHttpRequest' : '']);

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

    // Catches: a report that prints the server's credentials (an `Authorization` header, `PHP_AUTH_PW`, `APP_SECRET`) or the tokens in the query string, the address
    // and the referrer of the administrator's own request: each is in the report's input (named and marked) and none of its values is printed
    public function testTheServersVariablesAreRedactedForCredentialsAndTokensInAddresses(): void
    {
        $pages = $this->pages();
        $request = Request::create('/admin/diagnostics/?access_token=seed-q-token-1&code=seed-q-code-2&page=1', 'GET', [], [], [], [
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'HTTP_AUTHORIZATION' => 'Bearer seed-bearer-3',
            'PHP_AUTH_PW' => 'seed-basic-pw-4',
            'APP_SECRET' => 'seed-app-secret-5',
            'HTTP_REFERER' => 'https://site.example/reset?code=seed-ref-code-6&page=2',
        ]);
        $context = new PageContext($request, new SitePage('Idno\Pages\Admin\Diagnostics', settingsPage: true));

        $report = (string) $pages->diagnostics($context)->getContent();

        foreach (['seed-q-token-1', 'seed-q-code-2', 'seed-bearer-3', 'seed-basic-pw-4', 'seed-app-secret-5', 'seed-ref-code-6'] as $seed) {
            $this->assertStringNotContainsString($seed, $report, $seed);
        }
        foreach (['"HTTP_AUTHORIZATION": "** REDACTED **"', '"PHP_AUTH_PW": "** REDACTED **"', '"APP_SECRET": "** REDACTED **"', 'access_token=[redacted]', 'code=[redacted]'] as $shown) {
            $this->assertStringContainsString($shown, $report, 'the input is in the report, marked: ' . $shown);
        }
        $this->assertStringContainsString('page=1', $report);
        $this->assertStringContainsString('page=2', $report);
    }

    // Catches: a plugin that prints a secret it read (its own copy of the configuration) in the text it adds to the report an administrator pastes into a support thread
    public function testTextAPluginAddsToTheReportHasTheSecretsTakenOut(): void
    {
        $pages = $this->pages();
        $this->site->configuration = ['config' => ['smtp_password' => 'seed-plugin-secret-1'], 'ini_config' => []];
        $this->site->sessionId = 'the-session-id-of-the-administrator';
        $this->site->addedToTheReport = ' [plugin: smtp seed-plugin-secret-1, session the-session-id-of-the-administrator, theme default]';

        $report = (string) $pages->diagnostics(self::context('/admin/diagnostics/', true))->getContent();

        $this->assertStringContainsString('[plugin: smtp ' . \Idno\Portability\SettingsRedactor::MARKER, $report, 'the plugin\'s text is in the report');
        $this->assertStringNotContainsString('seed-plugin-secret-1', $report);
        $this->assertStringNotContainsString('the-session-id-of-the-administrator', $report);
        $this->assertStringContainsString('theme default]', $report, 'another cookie\'s value (`theme=default`) is no secret: the word stays');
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

    // Catches: a missing PHP extension that the page's requirements section shows but the report an administrator sends for help leaves out
    public function testTheReportAndThePageBothListWhichRequiredExtensionIsMissing(): void
    {
        $pages = $this->pages();
        $this->site->missingExtension = \Idno\Install\ServerChecks::EXTENSIONS[2];

        $pages->diagnostics(self::context('/admin/diagnostics/'));
        $report = (string) $pages->diagnostics(self::context('/admin/diagnostics/', true))->getContent();

        $extensions = array_column($this->drawer->templates[0][1]['requirements']['extensions'], 'loaded', 'name');
        $this->assertFalse($extensions[\Idno\Install\ServerChecks::EXTENSIONS[2]]);
        $this->assertTrue($extensions[\Idno\Install\ServerChecks::EXTENSIONS[0]]);
        $this->assertMatchesRegularExpression('/' . preg_quote(\Idno\Install\ServerChecks::EXTENSIONS[2], '/') . ' *: *missing/i', $report);
    }

    // Catches: the Diagnostics page or its report holding up an administrator while the site asks GitHub whether a newer version exists (the check belongs to the About page and the admin home, after they have drawn)
    public function testDiagnosticsMakesNoRequestAndStatesTheInstalledVersion(): void
    {
        $pages = $this->pages();

        $pages->diagnostics(self::context('/admin/diagnostics/'));
        $report = (string) $pages->diagnostics(self::context('/admin/diagnostics/', true))->getContent();

        $this->assertSame([], self::$versionRequests);
        $this->assertStringContainsString('Version ' . $this->site->version(), $report);
    }

    // Catches: the script being sent HTML or a cacheable answer, or a version text the script would show as markup (it is a string in JSON, sniffing off, never cached)
    public function testTheVersionAnswerIsJsonThatIsNotSniffedAndNeverCached(): void
    {
        $pages = $this->pages();
        self::$versionAnswers = ["version = '2.0.1'\nbuild = 2999010101\n"];
        $context = self::context('/admin/version/', true);

        $response = $pages->version($context);

        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(['installed' => '2.0.0', 'latest' => '2.0.1', 'newer' => true], json_decode((string) $response->getContent(), true));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(['Cache-Control' => ['private, no-store']], $context->cachingLines());
    }

    // Catches: a slow lookup of the newer version holding the administrator's session lock, so their next click on any admin page waits for it
    public function testTheSessionIsLetGoOfBeforeTheLookupIsMade(): void
    {
        $pages = $this->pages();
        self::$versionAnswers = ["version = '2.0.1'\n"];

        $pages->version(self::context('/admin/version/', true));

        $this->assertSame(['release', 'lookup'], self::$order);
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

    /** @return array<string, array{0: mixed, 1: ?string, 2?: string}> what the form sends for the language, what is stored then (null: no language is stored), the language the site holds (de_DE unless given) */
    public static function languages(): array
    {
        return [
            'a language of the list' => ['sw_KE', 'sw_KE'],
            'each visitor\'s own' => ['', ''],
            'no field at all' => [null, null],
            'a language nobody offers' => ['xx_YY', null],
            'the wrong letter case' => ['SW_KE', null],
            'a trailing space' => ['sw_KE ', null],
            'a path' => ['../x', null],
            'the language the site holds, when it has a suffix that is stripped when it is read' => ['en_GB@euro', null, 'en_GB@euro'],
            'a null byte' => ["sw_KE\0", null],
            'a list' => [['sw_KE'], null],
        ];
    }

    /**
     * Catches: a language that nobody ships (or one made up to build a path) being stored from a hand-made request; a refused language leaves the stored
     * one, says so and still saves the rest of the form.
     *
     * @dataProvider languages
     */
    public function testOnlyALanguageTheFormOffersIsStored(mixed $sent, ?string $stored, string $held = 'de_DE'): void
    {
        $pages = $this->pages(['language' => $held]);

        $pages->saveHome(self::posted('/admin/', ['title' => 'Still Saved'] + ($sent === null ? [] : ['language' => $sent])));

        $this->assertSame('Still Saved', $this->site->saved['title']);
        if ($stored === null) {
            $this->assertArrayNotHasKey('language', $this->site->saved);
        } else {
            $this->assertSame($stored, $this->site->saved['language']);
        }
        $this->assertSame($sent !== null && $stored === null, $this->refusals() !== [], 'the administrator is told when a language is refused');
    }

    /** Catches: a site set to a language the form does not offer (en_GB) being switched to another by the form, or losing its language on the next save. */
    public function testTheLanguageTheSiteIsAlreadySetToIsKeptEvenWhenTheFormDoesNotOfferIt(): void
    {
        $pages = $this->pages(['language' => 'en_GB']);

        $pages->saveHome(self::posted('/admin/', ['title' => 'T', 'language' => 'en_GB']));
        $this->assertSame('en_GB', $this->site->saved['language']);

        $pages = $this->pages(['language' => 'en_GB']);
        $pages->saveHome(self::posted('/admin/', ['title' => 'T', 'language' => 'pt_BR']));
        $this->assertArrayNotHasKey('language', $this->site->saved, 'a second language the form does not offer is refused');
    }

    /** @return array<string, array{string, string}> what is typed, what is stored ('' for nothing stored, null for refused) */
    public static function hubs(): array
    {
        return [
            'an https address' => ['https://hub.example/websub', 'https://hub.example/websub'],
            'an address with spaces around it' => ['  https://hub.example/  ', 'https://hub.example/'],
            'no hub at all' => ['', ''],
            'an address that closes the header\'s brackets and adds a link' => ['https://hub.example/>; rel="authorization_endpoint", <https://evil.example/auth', null],
            'an address with a line break' => ["https://hub.example/\r\nSet-Cookie: a=b", null],
            'an address with a bracket' => ['https://hub.example/<x', null],
            'a script address' => ['javascript:alert(1)', null],
            'an address with no scheme' => ['//hub.example/', null],
            'text' => ['a hub', null],
        ];
    }

    /**
     * Catches: a hub that is written into a `Link` header on every page, and asked by the server when a post is published, being stored as typed: one
     * with a `>` forges other links, one with a line break makes every page fail. A refused hub leaves the stored one and says so; the rest is saved.
     *
     * @dataProvider hubs
     */
    public function testTheHubIsStoredOnlyWhenItIsAPlainWebAddress(string $typed, ?string $stored): void
    {
        $pages = $this->pages();

        $pages->saveHome(self::posted('/admin/', ['hub' => $typed, 'title' => 'Still Saved']));

        $this->assertSame('Still Saved', $this->site->saved['title']);
        if ($stored === null) {
            $this->assertArrayNotHasKey('hub', $this->site->saved, 'the stored hub is unchanged');
            $this->assertCount(1, $this->refusals());
            $this->assertCount(1, $this->messages->messages, 'a refusal is said instead of "saved"');
            $this->assertStringNotContainsString('evil', $this->messages->messages[0][0], 'what was typed is not repeated');
        } else {
            $this->assertSame($stored, $this->site->saved['hub']);
            $this->assertSame([], $this->refusals());
        }
    }

    /** @return array<string, array{string, ?int}> */
    public static function pageSizes(): array
    {
        return [
            'one' => ['1', 1], 'a hundred' => ['100', 100], 'ten' => [' 10 ', 10], 'left empty' => ['', 0],
            'above the largest' => ['101', null], 'a huge number' => ['99999999999999999999', null], 'zero' => ['0', null],
            'negative' => ['-5', null], 'text' => ['many', null], 'exponent' => ['1e9', null], 'decimal' => ['2.5', null],
        ];
    }

    /**
     * Catches: an items-per-page number that makes the home page load every post (a denial of service on the home page), or that is no number. Left
     * empty it keeps what the site has, without a message; anything outside 1 to 100 keeps it and says so.
     *
     * @dataProvider pageSizes
     */
    public function testItemsPerPageIsFromOneToAHundred(string $typed, ?int $stored): void
    {
        $pages = $this->pages();

        $pages->saveHome(self::posted('/admin/', ['items_per_page' => $typed]));

        if ($stored === null) {
            $this->assertArrayNotHasKey('items_per_page', $this->site->saved);
            $this->assertCount(1, $this->refusals());
        } elseif ($stored === 0) {
            $this->assertArrayNotHasKey('items_per_page', $this->site->saved);
            $this->assertSame([], $this->refusals());
        } else {
            $this->assertSame($stored, $this->site->saved['items_per_page']);
            $this->assertSame([], $this->refusals());
        }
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
    /**
     * Checks that the privacy box is saved as ticked only when the site may be made private, and that a private site stays private while its box is ticked.
     *
     * @dataProvider privacyCases
     */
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

        $this->assertCount(1, $this->messages->messages);
        $this->assertSame('alert-danger', $this->messages->messages[0][1], 'the failure is an error message');
    }

    /** @return list<array{string, string}> the error messages the administrator was shown */
    private function refusals(): array
    {
        return array_values(array_filter($this->messages->messages, static fn (array $message): bool => $message[1] === 'alert-danger'));
    }

    // Catches: a settings save that worked and said nothing, so the administrator cannot tell whether it did.
    public function testASaveThatWorkedSaysSoAndOneWithARefusalDoesNot(): void
    {
        $this->pages()->saveHome(self::posted('/admin/', ['title' => 'Saved']));
        $this->assertCount(1, $this->messages->messages);
        $this->assertSame('alert-info', $this->messages->messages[0][1]);

        $this->messages->messages = [];
        $this->pages()->saveHome(self::posted('/admin/', ['items_per_page' => '500']));
        $this->assertSame([], array_filter($this->messages->messages, static fn (array $m): bool => $m[1] !== 'alert-danger'), 'no "saved" next to a refusal');
    }
}

/**
 * Stands in for what the administration pages ask the site, with values and recordings the tests set.
 */
final class FakeAdministration implements SiteAdministration
{
    /** @var array{config: array<mixed>, ini_config: array<mixed>} */
    public array $configuration = ['config' => [], 'ini_config' => []];

    /** @var array<mixed> */
    public array $session = [];

    public bool $packaged = true;

    public string $addedToTheReport = "(a plugin's lines)";

    /** @var array<mixed> */
    public array $statistics = [];

    /** @var list<string> */
    public array $reportsAsked = [];

    public string $compose = '';

    public bool $mail = false;

    /**
     * The compose address the test set.
     */
    public function firstComposeUrl(): string
    {
        return $this->compose;
    }

    /**
     * Whether mail is set up, as the test set it.
     */
    public function mailIsSetUp(): bool
    {
        return $this->mail;
    }

    /**
     * A synchronous queue.
     */
    public function queueIsAsynchronous(): bool
    {
        return false;
    }

    /**
     * Records the report that was asked for and gives the statistics the test set.
     */
    public function statistics(string $report): array
    {
        $this->reportsAsked[] = $report;

        return $this->statistics;
    }

    /**
     * Records that the session was let go of, in the order of the version check.
     */
    public function releaseSession(): void
    {
        AdminControllerTest::$order[] = 'release';
    }

    /**
     * A fixed version number.
     */
    public function installedVersion(): string
    {
        return '2.0.0';
    }

    /**
     * A fixed build number.
     */
    public function build(): string
    {
        return '2026010100';
    }

    /**
     * Whether the release is packaged, as the test set it.
     */
    public function isPackaged(): bool
    {
        return $this->packaged;
    }

    /**
     * Always HTTPS.
     */
    public function isSecure(): bool
    {
        return true;
    }

    /**
     * The running PHP's version.
     */
    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    public ?string $missingExtension = null;

    /**
     * No filesystem setting.
     */
    public function isExtensionLoaded(string $extension): bool
    {
        return $extension !== $this->missingExtension;
    }

    /**
     * Whether the extension is loaded: every one is, except the one the test names as missing.
     */
    public function configRecordCount(): int
    {
        return 1;
    }

    /**
     * One configuration record.
     */
    public function filesystem(): string
    {
        return '';
    }

    /**
     * An upload folder that is not configured.
     */
    public function uploadFolder(): array
    {
        return ['configured' => false, 'resolved' => null, 'directory' => false, 'readable' => false, 'writable' => false];
    }

    /**
     * No object storage: the files are in a folder.
     */
    public function objectStorageCheck(): ?\Idno\Storage\Files\FilesCheck
    {
        return null;
    }

    /**
     * The basics unchanged.
     */
    public function filterBasics(array $basics): array
    {
        return $basics;
    }

    /**
     * The configuration the test set.
     */
    public function configurationForDiagnosticsReport(): array
    {
        return $this->configuration;
    }

    /**
     * The session data the test set.
     */
    public function sessionForDiagnosticsReport(): array
    {
        return $this->session;
    }

    /**
     * The report with the lines the test says a plugin adds.
     */
    public function filterDiagnosticsReport(string $report): string
    {
        return $report . $this->addedToTheReport;
    }

    public string $hub = '';

    public string $sessionId = '';

    public bool $mayBePrivate = true;

    public bool $private = false;

    public bool $saves = true;

    /** @var array<string, string|int|bool> */
    public array $saved = [];

    /**
     * The hub setting the test set.
     */
    public function storedHub(): string
    {
        return $this->hub;
    }

    /**
     * The session id the test set.
     */
    public function sessionIdForDiagnosticsReport(): string
    {
        return $this->sessionId;
    }

    /**
     * Whether the test lets the administrator make the site private.
     */
    public function canMakeSitePrivate(): bool
    {
        return $this->mayBePrivate;
    }

    /**
     * Whether the site is private, as the test set it.
     */
    public function isSitePrivate(): bool
    {
        return $this->private;
    }

    /**
     * Records the settings it is given, and answers whether the test lets the save work.
     */
    public function saveSiteSettings(array $settings): bool
    {
        $this->saved = $settings;

        return $this->saves;
    }

    /**
     * The release's version and build, fixed.
     */
    public function version(): string
    {
        return '2.0.0+1';
    }

}
