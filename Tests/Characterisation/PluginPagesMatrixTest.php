<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\AnswerMatrix;
use Tests\Support\PrivateSiteTestCase;
use Tests\Support\RecordedAnswers;

/**
 * What every address of the bundled plugins' pages answers to every kind of caller and to every method: one line a cell in
 * `fixtures/plugin-pages-matrix.txt`, recorded from the pages as they are (the engine and the line are `Tests\Support\AnswerMatrix`'s; see
 * SettingsPagesMatrixTest for what a line holds). The pages are Like's callback, the Styles, Webhooks, Home page content and Static pages
 * administration, the Styles stylesheet, the static pages' edit, delete, home page and reorder addresses and their permalink, the IndiePub account
 * and IndieAuth, token and Micropub endpoints, and ActivityPub's actor, outbox, followers, following, inboxes, quote stamp, NodeInfo and
 * administration. Both spellings of the static pages' selector (`staticpage` and `staticpages`) are asked once each, and an address that takes an id
 * or a handle is asked with one the site has and one it has not.
 *
 * The site is a shared one with Ada (an administrator) and Bob (a member who holds an IndieAuth access token), a public note of Bob's, a static page
 * in a category, a stored stylesheet and a stored webhook. Callers: `visitor`, `member` (Bob), `admin` (Ada) by session, `member-signed` and
 * `admin-signed` (an API signature and no cookie), `member-bearer` (Bob's access token, for the two addresses that take one), and `visitor@private`, a
 * visitor of the same site served as a private one (an extra server on the same database, `walled_garden`: no federation address answers there).
 * Forms: `get`, `head`, `xhr` (a GET by script), `post` (no form token, an empty body), `post-token` (a session's POST with its form token), `put` and
 * `delete` (no form token, an empty body). A POST with a token is asked where it changes nothing; what the pages that write store is held by
 * PluginWritesAnswersTest. No cell writes: the shared site's fingerprint is compared after the test.
 */
final class PluginPagesMatrixTest extends PrivateSiteTestCase
{
    use RecordedAnswers;
    use AnswerMatrix;

    protected const SHARED_SITE = true;

    private const FWD = '/(fwd=)[A-Za-z0-9_%,=.-]+/';

    private const FWD_WHY = 'the sign-in link of a refusal carries the address asked, which holds the address of this run\'s site or the signature of its quote stamp';

    /** Cells that answer differently ON PURPOSE, by glob of the cell's key => [reason, [field => value now]]: see AnswerMatrix. */
    public const CHANGED = [];

    /** Cells whose `main` shows the server in a way no fragment can name: see AnswerMatrix. */
    public const ENVIRONMENT = [];

    /** @var array<string, list<array{0: string, 1: string, 2: string}>> see AnswerMatrix */
    public const MASKS = [
        '* /indieauth/auth/?me=**' => [[self::FWD, '$1{request}', self::FWD_WHY]],
        '* /activitypub/quote-stamp/**' => [[self::FWD, '$1{request}', self::FWD_WHY]],
        '{get,xhr} /nodeinfo/2.0/ as **' => [['/("name": "[^"]*",\s+"version": ")[^"]+/', '$1{release}', 'the release of the software, which every version changes']],
    ];

    private const ADA_KEY = 'ada-api-key-for-the-plugin-matrix';

    private const BOB_KEY = 'bob-api-key-for-the-plugin-matrix';

    private const PASSWORD = 'plugin-matrix-passphrase-7';

    private const BOB_TOKEN = 'bob-access-token-for-the-plugin-matrix';

    private const STATIC_PAGE = '00000000000040008000000000000051';

    private const NOTE = '00000000000040008000000000000041';

    private const NOTE_UUID = 'https://matrix.example/view/00000000000040008000000000000041';

    private const STYLES = 'body { color: #112233; }';

    private const WEBHOOK = 'https://hooks.example/plugin-matrix-hook';

    private const STAMP_OBJECT = 'https://remote.example/notes/quoting-bob';

    /** @var array<string, array<string, string>> the session cookies by test class and handle */
    private static array $cookies = [];

    /** @var array<string, array<string, string>> the form token of each handle's session, by test class */
    private static array $tokens = [];

    /** @var array<string, string> the message the site adds when a POST has no valid form token, by test class */
    private static array $refusals = [];

    /** @var array<string, array<string, string>> what the seeding made that an address names (placeholders), by test class */
    private static array $seeded = [];

    /** The address of the second server, which serves the same site as a private one. */
    private string $privateUrl = '';

    protected function siteEnvironment(): array
    {
        return [];
    }

    protected function seedSharedSite(): void
    {
        $seeded = $this->runInSite(str_replace(
            ['%ADA_KEY%', '%BOB_KEY%', '%PASSWORD%', '%BOB_TOKEN%', '%PAGE%', '%NOTE%', '%NOTE_UUID%', '%STYLES%', '%WEBHOOK%', '%OBJECT%', '%PUBLIC_KEY%'],
            [
                $this->literal(self::ADA_KEY), $this->literal(self::BOB_KEY), $this->literal(self::PASSWORD), $this->literal(self::BOB_TOKEN), $this->literal(self::STATIC_PAGE),
                $this->literal(self::NOTE), $this->literal(self::NOTE_UUID), $this->literal(self::STYLES), $this->literal(self::WEBHOOK), $this->literal(self::STAMP_OBJECT),
                $this->literal((string) (new \ReflectionClassConstant(\Tests\Templating\RenderedSiteTestCase::class, 'PUBLIC_KEY'))->getValue()),
            ],
            <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $config = $site->config();
        $config->title = 'The Plugin Matrix Site';
        $config->styles = ['css' => %STYLES%];
        $config->webhook_syndication = [['url' => %WEBHOOK%, 'title' => 'hooks.example']];
        $config->default_feed_content = false;
        $config->staticPages = ['categories' => "Docs\nAbout"];
        $config->save();
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        $make = static function (string $id, string $handle, string $name, string $key, bool $admin) use ($at): \Idno\Entities\User {
            $user = new \Idno\Entities\User();
            $user->_id = $id;
            $user->uuid = 'https://matrix.example/view/' . $id;
            $user->handle = $handle;
            $user->email = $handle . '@example.com';
            $user->setTitle($name);
            $user->setPassword(%PASSWORD%);
            if ($admin) {
                $user->setAdmin(true);
            }
            $user->created = $at('2026-01-02 09:00:00');
            $user->profile = ['description' => ''];
            $user->apikey = $key;
            $user->publicKeyPem = %PUBLIC_KEY%;
            if (!$user->save(true)) {
                throw new \RuntimeException($handle . ' not saved');
            }

            return $user;
        };
        $ada = $make('00000000000040008000000000000001', 'ada', 'Ada Administrator', %ADA_KEY%, true);
        $bob = $make('00000000000040008000000000000002', 'bob', 'Bob Member', %BOB_KEY%, false);
        $bob->indieauth_tokens = [%BOB_TOKEN% => ['me' => '', 'redirect_uri' => 'https://client.example/callback', 'scope' => 'create media', 'client_id' => 'https://client.example/', 'issued_at' => $at('2026-02-01 10:00:00')]];
        $bob->save(true);
        // Bob's token is stored as an earlier version stored it; looking it up once indexes it, so that no request the test makes writes the index
        \Idno\Core\Idno::container()->get(\IdnoPlugins\IndiePub\Service\Tokens::class)->ownerOf(%BOB_TOKEN%);
        $note = new \IdnoPlugins\Status\Status();
        $note->_id = %NOTE%;
        $note->uuid = %NOTE_UUID%;
        $note->body = 'Bob publishes a note anyone can read.';
        $note->setOwner($bob);
        $note->setAccess('PUBLIC');
        $note->setPublishStatus('published');
        $note->created = $at('2026-03-14 12:00:00');
        $note->setSlugResilient('Bob publishes a note anyone can read.');
        if (!$note->save(true)) {
            throw new \RuntimeException('note not saved');
        }
        $page = new \IdnoPlugins\StaticPages\StaticPage();
        $page->_id = %PAGE%;
        $page->title = 'About this site';
        $page->body = '<p>What this site is for.</p>';
        $page->category = 'Docs';
        $page->setOwner($ada);
        $page->setAccess('PUBLIC');
        $page->setPublishStatus('published');
        $page->created = $at('2026-03-15 12:00:00');
        $page->setSlugResilient('About this site');
        if (!$page->save(true)) {
            throw new \RuntimeException('static page not saved');
        }
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        foreach ([$ada, $bob, $note, $page] as $entity) {
            $record = $store->findById('entities', (string) $entity->getID());
            $record['updated'] = $at('2026-03-20 12:00:00');
            $store->save('entities', $record);
        }

        return [
            'slug' => $page->getSlug(),
            'stampSignature' => \IdnoPlugins\ActivityPub\ActivityBuilder::quoteStampSignature(%NOTE_UUID%, %OBJECT%),
        ];
        PHP
        ));
        $this->assertIsArray($seeded);
        $class = static::class;
        self::$seeded[$class] = $seeded;
        self::$cookies[$class] = ['ada' => $this->loginCookie('ada', self::PASSWORD), 'bob' => $this->loginCookie('bob', self::PASSWORD)];
        foreach (['ada', 'bob'] as $handle) {
            $page = $this->site()->request('GET', 'account/settings/', ['Cookie' => self::$cookies[$class][$handle]]);
            $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $page->body, $found), $handle . '\'s form carries a token');
            self::$tokens[$class][$handle] = $found[1];
        }
        // the message the site adds for a POST with no form token, as it makes it: from a page known to refuse one (the account settings)
        $this->site()->request('POST', 'account/settings/', ['Cookie' => self::$cookies[$class]['bob']], '');
        $refusal = $this->matrixMessagesAfter(self::$cookies[$class]['bob'], $this->site());
        $this->assertCount(1, $refusal, 'a POST with no form token leaves one message in the session');
        self::$refusals[$class] = $refusal[0];
        // what a page writes the first time it is loaded is written now, so that no cell writes
        foreach ($this->addresses() as $label => $spec) {
            $this->site()->request('GET', $this->realPath($label), ['Cookie' => self::$cookies[$class]['ada']]);
            $this->matrixMessagesAfter(self::$cookies[$class]['ada'], $this->site());
        }
    }

    public static function tearDownAfterClass(): void
    {
        unset(self::$cookies[static::class], self::$tokens[static::class], self::$refusals[static::class], self::$seeded[static::class]);
        parent::tearDownAfterClass();
    }

    /**
     * The addresses: each by its label, the path with placeholders for what the seeding made (`{page}` and `{slug}` the static page, `{site}` the site's own address, encoded (what an IndieAuth client sends when it was given the site's name), `{stamp}` the signature of the quote stamp). `body` is what a POST sends, `token` the sessions a POST
     * with the form token is asked as (only where it changes nothing), `bearer` whether Bob's access token is a caller. A cell never changes the shared site (the fingerprint is
     * compared afterwards): what the pages store when a request is accepted is held by PluginWritesAnswersTest.
     *
     * @return array<string, array{body?: array<string, mixed>, token?: list<string>, bearer?: bool}>
     */
    private function addresses(): array
    {
        $stamp = '/activitypub/quote-stamp/' . self::b64(self::NOTE_UUID) . '/' . self::b64(self::STAMP_OBJECT) . '/{stamp}';

        return [
            '/like/callback/' => [],
            '/like/callback/?url=https%3A%2F%2Fmatrix.example%2Fa-page' => [],
            '/admin/homepage/' => ['token' => ['member']],
            '/admin/webhooks/' => ['body' => ['webhooks' => [self::WEBHOOK], 'titles' => ['hooks.example']]],
            '/admin/styles/' => ['body' => ['css' => self::STYLES]],
            '/styles/site/' => [],
            '/admin/staticpages/' => [],
            '/admin/staticpages/add/' => [],
            '/admin/staticpages/edit/' => [],
            '/admin/staticpages/delete/' => [],
            '/admin/staticpages/reorder/' => [],
            '/admin/staticpages/reorder/page/' => [],
            '/staticpage/homepage/set/{page}/' => ['token' => ['member']],
            '/staticpages/homepage/set/missing-page/' => [],
            '/staticpages/homepage/clear/{page}/' => [],
            '/staticpage/homepage/clear/missing-page/' => [],
            '/staticpage/edit/' => [],
            '/staticpages/edit/' => [],
            '/staticpage/edit/{page}/' => [],
            '/staticpages/edit/missing-page/' => [],
            '/staticpage/delete/{page}/' => ['token' => ['member']],
            '/staticpages/delete/missing-page/' => [],
            '/pages/{slug}/' => [],
            '/pages/no-such-page/' => [],
            '/account/indiepub/' => [],
            '/account/indiepub/add/' => [],
            '/account/indiepub/revoke/' => [],
            '/indieauth/approve/' => [],
            '/indieauth/auth/' => [],
            '/indieauth/auth/?me={site}&client_id=https%3A%2F%2Fclient.example%2F&redirect_uri=https%3A%2F%2Fclient.example%2Fcb&state=xyz&response_type=code' => [],
            '/indieauth/token/' => ['bearer' => true],
            '/micropub/endpoint/' => ['bearer' => true],
            '/micropub/endpoint/?q=config' => ['bearer' => true],
            '/micropub/endpoint/?q=syndicate-to' => ['bearer' => true],
            '/micropub/endpoint/?q=no-such-query' => ['bearer' => true],
            '/actor/bob/' => [],
            '/actor/nobody/' => [],
            '/actor/bob/outbox/' => [],
            '/actor/bob/outbox/?page=1' => [],
            '/actor/nobody/outbox/' => [],
            '/actor/bob/followers/' => [],
            '/actor/nobody/followers/' => [],
            '/actor/bob/following/' => [],
            '/actor/nobody/following/' => [],
            $stamp => [],
            '/activitypub/quote-stamp/' . self::b64(self::NOTE_UUID) . '/' . self::b64(self::STAMP_OBJECT) . '/0000' => [],
            '/activitypub/quote-stamp/?target={target}&object={object}&sig={stamp}' => [],
            '/activitypub/quote-stamp/' => [],
            '/.well-known/nodeinfo/' => [],
            '/nodeinfo/2.0/' => [],
            '/admin/activitypub/' => [],
            '/actor/bob/inbox/' => [],
            '/actor/nobody/inbox/' => [],
            '/inbox/' => [],
        ];
    }

    private static function b64(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    /** The address a cell asks: the label with the placeholders filled in. */
    private function realPath(string $label, ?string $site = null): string
    {
        $seeded = self::$seeded[static::class];
        $site ??= $this->baseUrl();

        return strtr($label, [
            '{page}' => self::STATIC_PAGE,
            '{slug}' => $seeded['slug'],
            '{site}' => rawurlencode($site),
            '{stamp}' => $seeded['stampSignature'],
            '{target}' => rawurlencode(self::NOTE_UUID),
            '{object}' => rawurlencode(self::STAMP_OBJECT),
        ]);
    }

    /**
     * The cells: each with its `key`, `site` (`open` or `private`), `form`, `path` (the label) and `caller`.
     *
     * @return list<array<string, string>>
     */
    protected function matrixCells(): array
    {
        $cells = [];
        $cell = static fn (string $site, string $form, string $path, string $caller): array => [
            'key' => $form . ' ' . $path . ' as ' . $caller . ($site === 'private' ? '@private' : ''), 'site' => $site, 'form' => $form, 'path' => $path, 'caller' => $caller,
        ];
        foreach ($this->addresses() as $path => $spec) {
            foreach (['visitor', 'member', 'admin', 'member-signed', 'admin-signed'] as $caller) {
                foreach (['get', 'head', 'xhr', 'post', 'put', 'delete'] as $form) {
                    $cells[] = $cell('open', $form, $path, $caller);
                }
            }
            foreach ($spec['token'] ?? ['member', 'admin'] as $caller) {
                $cells[] = $cell('open', 'post-token', $path, $caller);
            }
            if (!empty($spec['bearer'])) {
                foreach (['get', 'head', 'xhr', 'post', 'put', 'delete'] as $form) {
                    $cells[] = $cell('open', $form, $path, 'member-bearer');
                }
            }
            foreach (['get', 'head', 'xhr', 'post', 'put', 'delete'] as $form) {
                $cells[] = $cell('private', $form, $path, 'visitor');
            }
        }

        return $cells;
    }

    /** Catches: any moved plugin page answering differently from the legacy page for some caller or method. */
    public function testEveryCallerGetsTheAnswerItGotBefore(): void
    {
        $this->privateUrl = $this->startExtraServer(['IDNO_WALLED_GARDEN' => '1']);
        $this->runAnswerMatrix();
    }

    protected static function matrixFixture(): string
    {
        return __DIR__ . '/fixtures/plugin-pages-matrix.txt';
    }

    protected static function matrixHeading(): string
    {
        return '# What every address of the bundled plugins\' pages answers to every kind of caller and method, recorded from the pages as they are: see PluginPagesMatrixTest.';
    }

    protected static function matrixScratchPrefix(): string
    {
        return 'idno-plugin-matrix-';
    }

    protected function matrixSecrets(): array
    {
        $seeded = self::$seeded[static::class] ?? [];

        return [self::ADA_KEY, self::BOB_KEY, self::PASSWORD, self::BOB_TOKEN, ...($seeded === [] ? [] : [$seeded['stampSignature']]),
            ...array_map(static fn (string $cookie): string => substr($cookie, (int) strpos($cookie, '=') + 1), array_values(self::$cookies[static::class] ?? []))];
    }

    protected function matrixSecretMasks(): array
    {
        $masks = ['{ada-key}' => self::ADA_KEY, '{bob-key}' => self::BOB_KEY, '{bob-token}' => self::BOB_TOKEN];
        if (isset(self::$seeded[static::class])) {
            $masks['{stamp-signature}'] = self::$seeded[static::class]['stampSignature'];
        }

        return $masks;
    }

    protected function matrixKnownAddresses(): array
    {
        return ['ada@example.com', 'bob@example.com'];
    }

    /**
     * Asks one cell.
     *
     * @return array{line: string, content: string, secret: bool, defect: string}
     */
    protected function matrixAnswer(array $cell): array
    {
        ['key' => $key, 'form' => $form, 'path' => $label, 'caller' => $caller] = $cell;
        $private = $cell['site'] === 'private';
        $client = $private ? new HttpSiteClient($this->privateUrl) : $this->site();
        $base = $private ? $this->privateUrl : $this->baseUrl();
        $path = $this->realPath($label, $base);
        $handle = str_starts_with($caller, 'admin') ? 'ada' : 'bob';
        $spec = $this->addresses()[$label];
        $headers = [];
        if ($form === 'xhr') {
            $headers['X-Requested-With'] = 'XMLHttpRequest';
        }
        if (str_ends_with($caller, '-signed')) {
            $headers += self::signedHeadersFor($handle, $handle === 'ada' ? self::ADA_KEY : self::BOB_KEY, $path);
        } elseif ($caller === 'member-bearer') {
            $headers['Authorization'] = 'Bearer ' . self::BOB_TOKEN;
        } elseif ($caller !== 'visitor') {
            $headers['Cookie'] = self::$cookies[static::class][$handle];
        }
        $method = match ($form) {
            'post', 'post-token' => 'POST',
            'put' => 'PUT',
            'delete' => 'DELETE',
            'head' => 'HEAD',
            default => 'GET',
        };
        $body = null;
        if ($method === 'POST' || $method === 'PUT' || $method === 'DELETE') {
            $body = '';
        }
        if ($form === 'post-token') {
            $body = ($spec['body'] ?? []) + ['__bTk' => self::$tokens[static::class][$handle], '__bTs' => (string) time(), '__bTa' => $base . ltrim($path, '/')];
        }
        $response = $client->request($method, $path, $headers, $body);
        $this->matrixNoteLeaks($key, $this->leaksIn($response, $caller));
        $token = null;
        if (in_array($form, ['post', 'post-token', 'put', 'delete'], true)) {
            // A POST with no form token is refused by the site, which leaves its message in the session; a page that accepted it would leave none, so the
            // session is read afterwards (which uses up what a request left in it, so that the next cell does not depend on this one)
            $cookie = $headers['Cookie'] ?? self::sessionCookieOrNull($response);
            $messages = $cookie === null ? [] : $this->matrixMessagesAfter($cookie, $client);
            if ($form === 'post') {
                $token = str_ends_with($caller, '-signed') || $caller === 'member-bearer' ? 'credential' : ($messages === [] ? 'none' : (in_array(self::$refusals[static::class], $messages, true) ? 'refused' : 'other'));
            } elseif ($form === 'post-token') {
                $token = 'given';
            }
        }

        return $this->matrixDescribe($response, $base, $key, $token);
    }

    /**
     * The seeded secrets an answer holds anywhere (status, every header, the body): both members' API keys, the password, a password hash, the form token and
     * the session id of the other member's session (a visitor's or a signed caller's answer may hold neither member's), and Bob's access token unless it
     * is Bob's own page or his own request.
     *
     * @return list<string>
     */
    private function leaksIn(SiteResponse $r, string $caller): array
    {
        $own = in_array($caller, ['visitor', 'member-bearer'], true) || str_ends_with($caller, '-signed') ? null : (str_starts_with($caller, 'admin') ? 'ada' : 'bob');
        $secrets = ['the API key of ada' => self::ADA_KEY, 'the API key of bob' => self::BOB_KEY, 'the seeded password' => self::PASSWORD, 'a password hash' => '$2y$'];
        if ($caller !== 'member' && $caller !== 'member-bearer' && $caller !== 'member-signed') {
            $secrets['the access token of bob'] = self::BOB_TOKEN;
        }
        foreach (['ada', 'bob'] as $handle) {
            if ($handle !== $own) {
                $secrets['the form token of ' . $handle . '\'s session'] = self::$tokens[static::class][$handle];
                $secrets['the session id of ' . $handle] = substr(self::$cookies[static::class][$handle], (int) strpos(self::$cookies[static::class][$handle], '=') + 1);
            }
        }
        $haystack = $r->status . "\n" . implode("\n", $r->lines) . "\n" . $r->body;
        $found = [];
        foreach ($secrets as $what => $secret) {
            if (str_contains($haystack, $secret)) {
                $found[] = $what;
            }
        }

        return $found;
    }
}
