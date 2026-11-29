<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * The same request answered by a real legacy page and by the fixture page a controller serves: the events each fires,
 * in order and with their data, who is let in and refused, the headers every page sends and, for an XHR request, the
 * router's. The legacy pages are `/_test/legacy-plain` (`Tests\Fixtures\LegacyPlainPage`, a page that does nothing in its handler but
 * answer) and `Tests\Fixtures\LegacyAccountDrawPage` (an account page); the fixtures are `/_test/site-page/state` and `/account`.
 * Nothing is typed in from `PageContractTest`: both sides are run and compared, so a case the legacy tests do not
 * pin is held to the legacy page all the same.
 *
 * Not compared: the class of the current page and the body class (they name each page), and the body.
 */
final class SitePageLifecycleEquivalenceTest extends PrivateSiteTestCase
{
    use LogsIn;

    private const LEGACY = '/_test/legacy-plain';

    private const FIXTURE = '/_test/site-page/state';

    private const LEGACY_ACCOUNT = '/account/_test-site-page/draw-legacy/';

    private const FIXTURE_ACCOUNT = '/_test/site-page/account';

    private const PASSWORD = 'correct-horse-battery-9';

    protected const SHARED_SITE = true;

    /** The file the site records the page events in: one for the class, so that its environment is the same for every test. */
    private static string $recordFile = '';

    protected function setUp(): void
    {
        self::$recordFile = self::$recordFile !== '' ? self::$recordFile : sys_get_temp_dir() . '/idno-site-pages-eq-' . bin2hex(random_bytes(6));
        parent::setUp();
    }

    protected function seedSharedSite(): void
    {
        $this->addUser('ada', self::PASSWORD, null, true);
        // the API key is made when it is first asked for: made here, so that no test makes it
        $this->apiKeyOf('ada');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$recordFile !== '' && is_file(self::$recordFile)) {
            unlink(self::$recordFile);
        }
        self::$recordFile = '';
        parent::tearDownAfterClass();
    }

    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_RECORD_PAGES' => self::$recordFile];
    }

    /**
     * What a request did that the two pages must share: its status, the kind of its body, the headers every page sends, and
     * each event with its data (the page's own class named `PAGE`).
     *
     * @param array<string, string>       $headers
     * @param string|array<string, string>|null $body
     *
     * @return array<string, mixed>
     */
    private function observe(SiteClient $client, string $method, string $path, string $pageClass, array $headers = [], string|array|null $body = null): array
    {
        file_put_contents(self::$recordFile, '');
        $response = $client->request($method, $path, $headers, $body);
        $events = [];
        foreach (array_filter(explode("\n", (string) file_get_contents(self::$recordFile))) as $line) {
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $events[] = [
                'event' => $event['event'],
                'page_class' => $event['page_class'] === $pageClass ? 'PAGE' : $event['page_class'],
                'arguments' => $event['arguments'],
                'type' => $event['type'],
                'xhr' => $event['xhr'],
                'permalink' => $event['permalink'],
                'owner' => $event['owner'],
            ];
        }

        return [
            'status' => $response->status,
            'content_type' => strtolower(trim((string) strtok((string) $response->header('Content-Type'), ';'))),
            'powered_by' => $response->header('X-Powered-By'),
            'clacks' => $response->header('X-Clacks-Overhead'),
            'fingerprint' => $response->header('X-Idno-Build-Fingerprint'),
            'page_head_header' => $response->header('X-Idno-Test-Page-Head'),
            'events' => $events,
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param list<string>          $skip    the keys of the observation that the two are not asked to share
     */
    private function assertSameAnswer(string $method, array $headers = [], bool $account = false, ?SiteClient $client = null, array $skip = []): void
    {
        $client ??= $this->site();
        $legacyPath = $account ? self::LEGACY_ACCOUNT : self::LEGACY;
        $fixturePath = $account ? self::FIXTURE_ACCOUNT : self::FIXTURE;
        $legacyClass = $account ? 'Tests\Fixtures\LegacyAccountDrawPage' : 'Tests\Fixtures\LegacyPlainPage';
        $legacy = $this->observe($client, $method, $legacyPath, $legacyClass, $headers);
        $fixture = $this->observe($client, $method, $fixturePath, 'Tests\Fixtures\SitePageFixture', $headers);
        foreach ($skip as $key) {
            unset($legacy[$key], $fixture[$key]);
        }

        $this->assertSame($legacy, $fixture, $method . ' ' . json_encode($headers));
    }

    /**
     * @return array<string, string>
     */
    private function member(): array
    {
        return ['Cookie' => $this->loginCookie('ada', self::PASSWORD)];
    }

    public function testAGetFiresTheSameEventsAndSendsTheSameHeaders(): void
    {
        $this->assertSameAnswer('GET', skip: ['content_type']);
        $this->assertSameAnswer('GET', $this->member(), skip: ['content_type']);
    }

    public function testAHeadFiresTheSameEvents(): void
    {
        $this->assertSameAnswer('HEAD', skip: ['content_type']);
    }

    public function testOptionsFiresTheSameEventsAndAnswersTheSameStatus(): void
    {
        $this->assertSameAnswer('OPTIONS', skip: ['content_type']);
    }

    public function testAnXhrRequestFiresTheSameEventsAndGetsTheHeadersOfARequestThatIsNotXhr(): void
    {
        $headers = ['X-Requested-With' => 'XMLHttpRequest'];
        $this->assertSameAnswer('GET', $headers, skip: ['content_type']);
        $this->assertSameAnswer('HEAD', $headers, skip: ['content_type']);

        // The one difference, on purpose: the legacy router sent an XHR GET its own caching lines, a controller's page sends the lines of the
        // same request that is not XHR.
        $legacy = $this->site()->request('GET', self::LEGACY, $headers);
        $fixture = $this->site()->request('GET', self::FIXTURE, $headers);
        $plain = $this->site()->request('GET', self::FIXTURE);
        $this->assertSame(['Mon, 26 Jul 1997 05:00:00 GMT'], $legacy->lines('Expires'));
        $this->assertSame(['no-store, no-cache, must-revalidate', 'post-check=0, pre-check=0'], $legacy->lines('Cache-Control'));
        foreach (['Expires', 'Pragma', 'Last-Modified', 'Cache-Control'] as $name) {
            $this->assertSame($plain->lines($name), $fixture->lines($name), $name);
        }
        $this->assertSame(['no-store, no-cache, must-revalidate'], $fixture->lines('Cache-Control'));
        $this->assertSame([], $fixture->lines('Last-Modified'));
    }

    public function testAMethodsRefusalAndEventsAreTheSameOnAWalledGarden(): void
    {
        $client = new HttpSiteClient($this->startExtraServer(['IDNO_WALLED_GARDEN' => '1']));

        // A visitor is refused (the page is not public) before page/head; a member is let in.
        $this->assertSameAnswer('GET', client: $client, skip: ['content_type']);
        $this->assertSameAnswer('HEAD', client: $client, skip: ['content_type']);
        $this->assertSameAnswer('GET', $this->member(), client: $client, skip: ['content_type']);
        $visitor = $this->observe($client, 'GET', self::FIXTURE, 'Tests\Fixtures\SitePageFixture');
        $this->assertSame(403, $visitor['status']);
        $this->assertSame([['page/ready']], [array_column($visitor['events'], 'event')]);
    }

    public function testAnApiRequestIsRefusedOnAnAccountPageAsOnALegacyOne(): void
    {
        $key = $this->apiKeyOf('ada');
        $legacy = $this->observe($this->site(), 'GET', self::LEGACY_ACCOUNT, 'Tests\Fixtures\LegacyAccountDrawPage', self::signedHeadersFor('ada', $key, self::LEGACY_ACCOUNT));
        $fixture = $this->observe($this->site(), 'GET', self::FIXTURE_ACCOUNT, 'Tests\Fixtures\SitePageFixture', self::signedHeadersFor('ada', $key, self::FIXTURE_ACCOUNT));

        $this->assertSame(403, $legacy['status']);
        // The same refusal: the status, the kind of body (JSON, for a signed request) and the events (the page begun, nothing more).
        $this->assertSame($legacy['status'], $fixture['status']);
        $this->assertSame($legacy['content_type'], $fixture['content_type']);
        // The events: the page begun, nothing more. The one difference is deliberate: the legacy router drew its 403 in a page it
        // built for the purpose (a second `page/ready`, for a page that is not the one refused); the controller's page is drawn in itself.
        $this->assertSame(['page/ready', 'page/ready'], array_column($legacy['events'], 'event'));
        $this->assertSame(['page/ready'], array_column($fixture['events'], 'event'));
        $this->assertSame($legacy['events'][0], $fixture['events'][0]);
        // The same request signed for a page that is not an account page is let in by both.
        $this->assertSame(200, $this->observe($this->site(), 'GET', self::LEGACY, 'Tests\Fixtures\LegacyPlainPage', self::signedHeadersFor('ada', $key, self::LEGACY))['status']);
        $this->assertSame(200, $this->observe($this->site(), 'GET', self::FIXTURE, 'Tests\Fixtures\SitePageFixture', self::signedHeadersFor('ada', $key, self::FIXTURE))['status']);
    }

    private const FIXTURE_POST = '/_test/site-page/post';

    /**
     * A session cookie and the form token of its login form.
     *
     * @return array{0: array<string, string>, 1: array<string, string>} the headers that carry the session, and the token fields
     */
    private function sessionAndToken(): array
    {
        $form = $this->site()->request('GET', 'session/login');

        return [['Cookie' => self::sessionCookie($form)], self::formToken($form->body, 'session/login')];
    }

    public function testAPostWithItsTokenFiresTheSameEvents(): void
    {
        [$headers, $token] = $this->sessionAndToken();
        $legacy = $this->observe($this->site(), 'POST', self::LEGACY, 'Tests\Fixtures\LegacyPlainPage', $headers, $token);
        $fixture = $this->observe($this->site(), 'POST', self::FIXTURE_POST, 'Tests\Fixtures\SitePageFixture', $headers, $token);

        $this->assertSame(['page/ready', 'page/head', 'page/post'], array_column($legacy['events'], 'event'));
        $this->assertSame($legacy['events'], $fixture['events']);
        $this->assertSame($legacy['powered_by'], $fixture['powered_by']);
    }

    public function testAPostWithoutItsTokenIsSentAwayByBothButTheControllersPageNeverHearsOfIt(): void
    {
        [$headers] = $this->sessionAndToken();
        $legacy = $this->observe($this->site(), 'POST', self::LEGACY, 'Tests\Fixtures\LegacyPlainPage', $headers);
        $fixture = $this->observe($this->site(), 'POST', self::FIXTURE_POST, 'Tests\Fixtures\SitePageFixture', $headers);

        $this->assertSame(302, $legacy['status']);
        $this->assertSame(302, $fixture['status']);
        // The one difference, on purpose: a legacy page fired `page/post` and then checked the token; the controller's page checks first.
        $this->assertSame(['page/ready', 'page/head', 'page/post'], array_column($legacy['events'], 'event'));
        $this->assertSame(['page/ready', 'page/head'], array_column($fixture['events'], 'event'));
        $this->assertSame(array_slice($legacy['events'], 0, 2), $fixture['events']);
    }

    public function testAPutWithoutItsTokenIsARefusalForALegacyPageAndForAControllersPage(): void
    {
        [$headers] = $this->sessionAndToken();
        $legacy = $this->observe($this->site(), 'PUT', self::LEGACY, 'Tests\Fixtures\LegacyPlainPage', $headers);
        $fixture = $this->observe($this->site(), 'PUT', self::FIXTURE_POST, 'Tests\Fixtures\SitePageFixture', $headers);

        // On purpose: a missing token is a refusal (403, nothing reported) for both, where Page::put() threw and was the reported 500 page.
        $this->assertSame(403, $legacy['status']);
        $this->assertSame(403, $fixture['status']);
        $this->assertSame(['page/ready', 'page/head', 'page/put'], array_column($legacy['events'], 'event'));
        $this->assertSame(['page/ready', 'page/head'], array_column($fixture['events'], 'event'));
    }

    public function testAMethodThePageDidNotDeclareIsA405WhereALegacyPageRanItsHandlersDefaults(): void
    {
        [$headers] = $this->sessionAndToken();
        // A legacy page has `put()` and `delete()` whatever it declares: they ask for the token and refuse (403) without one. PATCH it never had.
        $legacyPut = $this->site()->request('PUT', self::LEGACY, $headers);
        $legacyPatch = $this->site()->request('PATCH', self::LEGACY, $headers);
        $this->assertSame(403, $legacyPut->status);
        $this->assertSame(404, $legacyPatch->status);

        $fixture = $this->observe($this->site(), 'PUT', '/_test/site-page/undeclared', 'Tests\Fixtures\SitePageFixture', $headers);
        $this->assertSame(405, $fixture['status']);
        $this->assertSame([], $fixture['events'], 'nothing is begun or fired');
        $this->assertStringContainsString('GET', (string) $this->site()->request('PUT', '/_test/site-page/undeclared', $headers)->header('Allow'));
    }

    public function testPatchCanBeDeclaredAndThenAsksForTheFormTokenToo(): void
    {
        [$headers] = $this->sessionAndToken();
        $path = '/_test/site-page/patch';

        $this->assertSame(403, $this->site()->request('PATCH', $path, $headers)->status, 'a PATCH with no token is refused as a PUT is');
        $signed = $this->site()->request('PATCH', $path, self::signedHeadersFor('ada', $this->apiKeyOf('ada'), $path));
        $this->assertSame(200, $signed->status, 'a signed API request needs no token');
        $this->assertSame('PATCH', $signed->json()['method']);
    }

    public function testAnXhrPostWithABadTokenIsRefusedWhereALegacyPageAnswered200(): void
    {
        [$headers] = $this->sessionAndToken();
        $headers += ['X-Requested-With' => 'XMLHttpRequest'];

        $legacy = $this->observe($this->site(), 'POST', self::LEGACY, 'Tests\Fixtures\LegacyPlainPage', $headers);
        $fixture = $this->observe($this->site(), 'POST', self::FIXTURE_POST, 'Tests\Fixtures\SitePageFixture', $headers);

        // `forward()` does nothing for an XHR request, so a legacy page went on and answered 200 with no body; a controller's page is refused.
        $this->assertSame(200, $legacy['status']);
        $this->assertSame(403, $fixture['status']);
        $this->assertSame(['page/ready', 'page/head', 'page/post'], array_column($legacy['events'], 'event'));
        $this->assertSame(['page/ready', 'page/head'], array_column($fixture['events'], 'event'));
    }
}
