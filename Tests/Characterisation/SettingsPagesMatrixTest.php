<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\AnswerMatrix;
use Tests\Support\PrivateSiteTestCase;

/**
 * Who is let into every `/account` and `/admin` page and the user search: every kind of caller asks every page in every form, and the status, the
 * Content-Type and the redirect of each answer are compared with its line in `fixtures/settings-pages-matrix.txt` (`Tests\Support\AnswerMatrix`).
 * The pages are the core routes under `/account` and `/admin` (`Tests/Kernel/fixtures/core-routes.php`) but the registration and password reset pages,
 * with `/admin/welcome/`, `/admin/version/` and `/search/users/`.
 *
 * Callers: `visitor`, `member` (Bob) and `admin` (Ada) by session, `member-signed` and `admin-signed` (an API signature and no cookie). Forms: `get`,
 * `json` (`?_t=json`), `jsonp`, `xhr` (a GET with `X-Requested-With`), and `post` and `put` (no form token, an empty body). A second server serves the
 * same site as a private one (`walled_garden`); its cells are written `<caller>@private`: a visitor in every form, `get` for the others, and a `post`
 * for a member and a signed member.
 *
 * No answer may hold a seeded secret (an API key, the password, a password hash, another session's id or form token). No cell writes: the shared
 * site's fingerprint is compared after the test, and what a page writes on its first load is written when the site is seeded.
 */
final class SettingsPagesMatrixTest extends PrivateSiteTestCase
{
    use AnswerMatrix;

    protected const SHARED_SITE = true;

    private const ADA_KEY = 'ada-api-key-for-the-matrix';

    private const BOB_KEY = 'bob-api-key-for-the-matrix';

    private const PASSWORD = 'matrix-passphrase-7';

    /** The pages a visitor of a site open to everybody may load: the three of the registration and the password reset are not this matrix's. */
    private const NOT_HERE = ['/account/register/?', '/account/password/?', '/account/password/reset/?'];

    /** @var array<string, array<string, string>> the session cookies by test class and handle */
    private static array $cookies = [];

    /** @var array<string, array<string, string>> the form token of each handle's session, by test class */
    private static array $tokens = [];

    /** The address of the second server, which serves the same site as a private one. */
    private string $privateUrl = '';

    /**
     * Gives the site no extra environment variables.
     */
    protected function siteEnvironment(): array
    {
        return [];
    }

    /**
     * Creates an administrator (ada) and a member (bob) with known API keys and a password, logs both in, reads their form tokens, and loads every page once so no later request writes first-load state.
     */
    protected function seedSharedSite(): void
    {
        $seeded = $this->runInSite(str_replace(
            ['%ADA_KEY%', '%BOB_KEY%', '%PASSWORD%'],
            [$this->literal(self::ADA_KEY), $this->literal(self::BOB_KEY), $this->literal(self::PASSWORD)],
            <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $site->config()->title = 'The Matrix Site';
        $site->config()->save();
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        $make = static function (string $id, string $handle, string $name, string $key, bool $admin) use ($at): void {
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
            if (!$user->save(true)) {
                throw new \RuntimeException($handle . ' not saved');
            }
        };
        $make('00000000000040008000000000000001', 'ada', 'Ada Administrator', %ADA_KEY%, true);
        $make('00000000000040008000000000000002', 'bob', 'Bob Member', %BOB_KEY%, false);
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        foreach (['ada', 'bob'] as $handle) {
            $user = \Idno\Entities\User::getByHandle($handle);
            $record = $store->findById('entities', (string) $user->getID());
            $record['updated'] = $at('2026-03-20 12:00:00');
            $store->save('entities', $record);
        }

        return true;
        PHP
        ));
        $this->assertTrue($seeded);
        $class = static::class;
        self::$cookies[$class] = ['ada' => $this->loginCookie('ada', self::PASSWORD), 'bob' => $this->loginCookie('bob', self::PASSWORD)];
        foreach (['ada', 'bob'] as $handle) {
            $page = $this->site()->request('GET', 'account/settings/', ['Cookie' => self::$cookies[$class][$handle]]);
            $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $page->body, $found), $handle . '\'s form carries a token');
            self::$tokens[$class][$handle] = $found[1];
        }
        // what a page writes the first time it is loaded (the time of a sweep) is written now, so that no cell writes
        foreach ($this->routes() as $path) {
            $this->site()->request('GET', $path, ['Cookie' => self::$cookies[$class]['ada']]);
        }
    }

    /**
     * Forgets the cookies and form tokens kept for this class.
     */
    public static function tearDownAfterClass(): void
    {
        unset(self::$cookies[static::class], self::$tokens[static::class]);
        parent::tearDownAfterClass();
    }

    /**
     * The sample paths of the routes: the keys of the core route table under /account and /admin, and the user search, less the three pages a visitor
     * uses, with /admin/welcome/ and /admin/version/, which the table does not list. A pattern's sample path is the pattern without its trailing `/?`,
     * and a slash.
     *
     * @return list<string> The sample paths, sorted, each ending in a slash
     */
    private function routes(): array
    {
        $core = require dirname(__DIR__) . '/Kernel/fixtures/core-routes.php';
        $keys = ['/admin/welcome/?', '/admin/version/?'];
        foreach ($core['routes'] as $key) {
            if ((str_starts_with($key, '/account') || str_starts_with($key, '/admin') || $key === '/search/users/?') && !in_array($key, self::NOT_HERE, true) && !isset($core['omitted'][$key])) {
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return array_map(static fn (string $key): string => substr($key, 0, -2) . '/', $keys);
    }

    /**
     * The cells: each with its `key`, `site` (`open` or `private`), `form`, `path` and `caller`.
     *
     * @return list<array<string, string>> One entry per request the matrix makes
     */
    protected function matrixCells(): array
    {
        $cells = [];
        $cell = static fn (string $site, string $form, string $path, string $caller): array => ['key' => self::keyOf($site, $form, $path, $caller), 'site' => $site, 'form' => $form, 'path' => $path, 'caller' => $caller];
        foreach ($this->routes() as $path) {
            foreach (['visitor', 'member', 'admin', 'member-signed', 'admin-signed'] as $caller) {
                foreach (['get', 'json', 'jsonp', 'xhr', 'post', 'put'] as $form) {
                    $cells[] = $cell('open', $form, $path, $caller);
                }
            }
        }
        foreach ($this->routes() as $path) {
            foreach (['get', 'json', 'jsonp', 'xhr', 'post', 'put'] as $form) {
                $cells[] = $cell('private', $form, $path, 'visitor');
            }
            foreach (['member', 'admin', 'member-signed', 'admin-signed'] as $caller) {
                $cells[] = $cell('private', 'get', $path, $caller);
            }
            foreach (['member', 'member-signed'] as $caller) {
                $cells[] = $cell('private', 'post', $path, $caller);
            }
        }

        return $cells;
    }

    /**
     * The name of a cell of the matrix: the form, the path and the caller, with `@private` added for the private site.
     */
    private static function keyOf(string $site, string $form, string $path, string $caller): string
    {
        return $form . ' ' . $path . ' as ' . $caller . ($site === 'private' ? '@private' : '');
    }

    /**
     * Catches: an account or administration page that opens to a visitor, a member or a signed request it should refuse (or refuses one it should let
     * in), answers in another type, or sends a refusal somewhere else, for any form of request, on an open site or a private one.
     */
    public function testEveryCallerIsLetIntoEveryPageAsTheTableSays(): void
    {
        $this->privateUrl = $this->startExtraServer(['IDNO_WALLED_GARDEN' => '1']);
        $this->runAnswerMatrix();
    }

    /** Catches: a settings page served (and its form drawn for anyone) to a request whose Host header is no host name, which is refused before any page runs. */
    public function testARequestWithAMalformedHostIsRefusedByEveryPage(): void
    {
        foreach ($this->routes() as $path) {
            $answer = $this->site()->request('GET', $path, ['Host' => 'bad host!']);
            $this->assertSame(400, $answer->status, $path);
            $this->assertStringNotContainsString('The Matrix Site', $answer->body, $path . ': no page of the site was drawn');
        }
    }

    /**
     * The file the matrix is kept in.
     */
    protected static function matrixFixture(): string
    {
        return __DIR__ . '/fixtures/settings-pages-matrix.txt';
    }

    /**
     * The first line of that file, saying what the matrix lists.
     */
    protected static function matrixHeading(): string
    {
        return '# Who is let into every account and admin page: the status, type and redirect each caller gets in each form (SettingsPagesMatrixTest).';
    }

    /** Asks one cell. */
    protected function matrixAnswer(array $cell): string
    {
        ['key' => $key, 'form' => $form, 'path' => $path, 'caller' => $caller] = $cell;
        $private = $cell['site'] === 'private';
        $client = $private ? new HttpSiteClient($this->privateUrl) : $this->site();
        $base = $private ? $this->privateUrl : $this->baseUrl();
        $handle = str_starts_with($caller, 'admin') ? 'ada' : 'bob';
        $headers = [];
        $query = '';
        if ($form === 'json') {
            $query = '?_t=json';
        } elseif ($form === 'jsonp') {
            $query = '?_t=jsonp&callback=cb';
        } elseif ($form === 'xhr') {
            $headers['X-Requested-With'] = 'XMLHttpRequest';
        }
        if (str_ends_with($caller, '-signed')) {
            $headers += self::signedHeadersFor($handle, $handle === 'ada' ? self::ADA_KEY : self::BOB_KEY, $path . $query);
        } elseif ($caller !== 'visitor') {
            $headers['Cookie'] = self::$cookies[static::class][$handle];
        }
        $method = match ($form) {
            'post' => 'POST',
            'put' => 'PUT',
            default => 'GET',
        };
        $response = $client->request($method, $path . $query, $headers, $method === 'GET' ? null : '');
        $this->matrixNoteLeaks($key, $this->leaksIn($response, $caller));
        return $this->matrixLine($response, $base);
    }

    /**
     * The seeded secrets an answer holds anywhere (status, every header, the body): both members' API keys, the password, a password hash, the form token and
     * the session id of the other member's session (a visitor's or a signed caller's answer may hold neither member's).
     *
     * @param SiteResponse $r      The answer to search
     * @param string       $caller Who made the request: which member, if any, owns the session whose token and cookie are allowed in it
     * @return list<string> What was found, named as in the list above; empty when nothing leaked
     */
    private function leaksIn(SiteResponse $r, string $caller): array
    {
        $own = $caller === 'visitor' || str_ends_with($caller, '-signed') ? null : (str_starts_with($caller, 'admin') ? 'ada' : 'bob');
        $secrets = ['the API key of ada' => self::ADA_KEY, 'the API key of bob' => self::BOB_KEY, 'the seeded password' => self::PASSWORD, 'a password hash' => '$2y$'];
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
