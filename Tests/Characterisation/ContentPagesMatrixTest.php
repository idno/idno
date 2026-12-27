<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\AnswerMatrix;

/**
 * Who is let into every page that edits, deletes or uploads content: every kind of caller asks every address in every form, and the status, the
 * Content-Type and the redirect of each answer are compared with its line in `fixtures/content-pages-matrix.txt` (`Tests\Support\AnswerMatrix`).
 *
 * The site is the permalink's (`PermalinkSiteCase`: Bob's post of each content type, fixed ids), with Dora, a member the site lets read and not write
 * (`read_only`). Addresses: for each content type's segment its new-post form, the form of Bob's post of that type and the delete address of that post;
 * the status form and delete address of Bob's photo for the members and the photo form and delete address of his note for the members (a post asked for
 * at the addresses of another type); the generic edit and delete addresses of Bob's note, the delete address of his photo's file, the annotation, share,
 * profile edit and place lookup addresses. Callers: `visitor`, `owner` (Bob), `member` (Carol), `admin` (Ada), `readonly` (Dora) by session, and
 * `owner-signed`, `member-signed` (an API signature and no cookie), and `visitor@private`, a visitor of the same site served as a private one (an extra
 * server on the same database, `walled_garden`). Forms: `get`, `json` (`?_t=json`), `post`, `put` and `delete` (no form token, an empty body).
 * A signed caller makes no `post` but where it is refused before anything is written (another member's post, its delete and its file).
 *
 * No answer may hold a seeded secret (an API key, the password, a password hash, another session's id or form token). No cell writes: the shared
 * site's fingerprint is compared after the test.
 */
final class ContentPagesMatrixTest extends PermalinkSiteCase
{
    use AnswerMatrix;

    protected const SHARED_SITE = true;

    /** The segment of each content type's addresses => the fixed id of Bob's post of that type (`PermalinkSiteCase`). */
    private const SEGMENTS = [
        'status' => '00000000000040008000000000000041',
        'reply' => '00000000000040008000000000000061',
        'entry' => '00000000000040008000000000000062',
        'photo' => '00000000000040008000000000000063',
        'media' => '00000000000040008000000000000064',
        'like' => '00000000000040008000000000000065',
        'checkin' => '00000000000040008000000000000066',
        'event' => '00000000000040008000000000000067',
        'rsvp' => '00000000000040008000000000000068',
    ];

    /** Bob's public note and his photo, and the file of the photo. */
    private const NOTE = '00000000000040008000000000000041';

    private const PHOTO = '00000000000040008000000000000063';

    private const PHOTO_FILE = '00000000000040008000000000000013';

    /** Bob's note for the members and his photo for the members: posts of one type asked for at the addresses of another. */
    private const SITE_NOTE = '00000000000040008000000000000042';

    private const SITE_PHOTO = '0000000000004000800000000000006a';

    private const SESSION_CALLERS = ['visitor', 'owner', 'member', 'admin', 'readonly'];

    private const HANDLES = ['owner' => 'bob', 'member' => 'carol', 'admin' => 'ada', 'readonly' => 'dora'];

    /** @var array<string, array<string, string>> the session cookie of each handle, by test class */
    private static array $cookies = [];

    /** @var array<string, array<string, string>> the form token of each handle's session, by test class */
    private static array $tokens = [];

    /** @var array<string, array<string, string>> the API key of each handle a signed caller signs with, by test class */
    private static array $keys = [];

    /** The address of the same site served as a private one (`walled_garden`). */
    private string $privateUrl = '';

    /** Seed the site the tests of this class share: the permalink content, the member who may read and not write, and for each member a session, a form token and (for two) the API key. */
    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
        $this->seedReadOnlyMember();
        $class = static::class;
        self::$keys[$class] = ['bob' => $this->storedKeyOf('bob'), 'carol' => $this->storedKeyOf('carol')];
        foreach (self::HANDLES as $handle) {
            self::$cookies[$class][$handle] = $this->sessionOf($handle);
            self::$tokens[$class][$handle] = $this->tokenWith(['Cookie' => self::$cookies[$class][$handle]]);
        }
    }

    /** A session of the member, logged in through the form (a member the site lets read and not write has no account settings to check it with). */
    private function sessionOf(string $handle): string
    {
        $form = $this->site()->request('GET', 'session/login');
        $cookie = self::sessionCookie($form);
        $login = $this->site()->request('POST', 'session/login', ['Cookie' => $cookie], self::formToken($form->body, 'session/login') + ['email' => $handle, 'password' => self::PASSWORD]);
        $this->assertSame(302, $login->status, $handle . ' logs in');
        $cookie = self::sessionCookieOrNull($login) ?? $cookie;
        $me = $this->site()->request('GET', 'currentUser?_t=json', ['Cookie' => $cookie]);
        $this->assertSame(200, $me->status, $handle . ' is logged in');
        $this->assertStringContainsString('profile\\/' . $handle, $me->body, $handle . ' is the member logged in');

        return $cookie;
    }

    /** Forget the sessions, tokens and keys this class kept. */
    public static function tearDownAfterClass(): void
    {
        unset(self::$cookies[static::class], self::$tokens[static::class], self::$keys[static::class]);
        parent::tearDownAfterClass();
    }

    /**
     * The addresses, each with whether a signed member's POST to it is refused before anything is written (Bob's post's edit and delete addresses and
     * his photo's file).
     *
     * @return array<string, bool> Each address, true where a signed member's POST to it is refused before anything is written
     */
    private static function addresses(): array
    {
        $addresses = [];
        foreach (self::SEGMENTS as $segment => $id) {
            $addresses['/' . $segment . '/edit/'] = false;
            $addresses['/' . $segment . '/edit/' . $id] = true;
            $addresses['/' . $segment . '/delete/' . $id] = true;
        }

        return $addresses + [
            '/status/edit/' . self::SITE_PHOTO => true,
            '/status/delete/' . self::SITE_PHOTO => true,
            '/photo/edit/' . self::SITE_NOTE => true,
            '/photo/delete/' . self::SITE_NOTE => true,
            '/edit/' . self::NOTE => true,
            '/delete/' . self::NOTE => true,
            '/attachment/' . self::PHOTO . '/' . self::PHOTO_FILE . '/' => true,
            '/annotation/post/' => false,
            '/share/' => false,
            '/profile/bob/edit/' => false,
            '/service/geo/geocoder/' => false,
        ];
    }

    /** Every cell of the table: each address asked in each form and as each caller, on the open site, and on the site served as a private one for a visitor. */
    protected function matrixCells(): array
    {
        $cells = [];
        $cell = static fn (string $form, string $path, string $caller, string $site = 'open'): array => [
            'key' => $form . ' ' . $path . ' as ' . $caller . ($site === 'private' ? '@private' : ''), 'form' => $form, 'path' => $path, 'caller' => $caller, 'site' => $site,
        ];
        foreach (self::addresses() as $path => $refusesSignedMember) {
            foreach (self::SESSION_CALLERS as $caller) {
                foreach (['get', 'json', 'post', 'put', 'delete'] as $form) {
                    $cells[] = $cell($form, $path, $caller);
                }
            }
            foreach (['owner-signed', 'member-signed'] as $caller) {
                foreach (['get', 'json', 'put', 'delete'] as $form) {
                    $cells[] = $cell($form, $path, $caller);
                }
            }
            // a visitor of the same site served as a private one, refused at its door
            foreach (['get', 'json', 'post', 'put', 'delete'] as $form) {
                $cells[] = $cell($form, $path, 'visitor', 'private');
            }
            if ($refusesSignedMember) {
                $cells[] = $cell('post', $path, 'member-signed');
            }
        }

        return $cells;
    }

    /**
     * Catches: a content form, delete or upload address that opens to a visitor, a member the site does not let write or another member's request (or
     * refuses the owner), answers in another type, or sends a refusal somewhere else, for any form of request.
     */
    public function testEveryCallerIsLetIntoEveryPageAsTheTableSays(): void
    {
        $this->privateUrl = $this->startExtraServer(['IDNO_WALLED_GARDEN' => '1']);
        $this->runAnswerMatrix();
    }

    /** Catches: a content form or delete address served (or acted on) for a request whose Host header is no host name, which is refused before any page runs. */
    public function testARequestWithAMalformedHostIsRefusedByEveryContentPage(): void
    {
        foreach (array_keys(self::addresses()) as $path) {
            $answer = $this->site()->request('GET', $path, ['Host' => 'bad host!']);
            $this->assertSame(400, $answer->status, $path);
            $this->assertStringNotContainsString('idno-main', $answer->body, $path . ': no page of the site was drawn');
        }
    }

    /** Asks one cell. */
    protected function matrixAnswer(array $cell): string
    {
        ['key' => $key, 'form' => $form, 'path' => $path, 'caller' => $caller] = $cell;
        $class = static::class;
        $private = ($cell['site'] ?? 'open') === 'private';
        $client = $private ? new HttpSiteClient($this->privateUrl) : $this->site();
        $base = $private ? $this->privateUrl : $this->baseUrl();
        $handle = self::HANDLES[str_replace('-signed', '', $caller)] ?? null;
        $headers = [];
        $query = '';
        if ($form === 'json') {
            $query = '?_t=json';
        }
        if (str_ends_with($caller, '-signed')) {
            $headers += self::signedHeadersFor((string) $handle, self::$keys[$class][$handle], $path . $query);
        } elseif ($handle !== null) {
            $headers['Cookie'] = self::$cookies[$class][$handle];
        }
        $method = match ($form) {
            'post' => 'POST',
            'put' => 'PUT',
            'delete' => 'DELETE',
            default => 'GET',
        };
        $response = $client->request($method, $path . $query, $headers, $method === 'GET' ? null : '');
        $this->matrixNoteLeaks($key, $this->leaksIn($response, $handle !== null && !str_ends_with($caller, '-signed') ? $handle : null));
        return $this->matrixLine($response, $base);
    }

    /**
     * The seeded secrets an answer holds anywhere: the signing members' API keys, the password, a password hash, and the form token and session id of any
     * session but the caller's own.
     *
     * @return list<string> What of those secrets the answer holds, each named as "the API key of bob" or "a password hash"; empty when none leaked
     */
    private function leaksIn(SiteResponse $r, ?string $own): array
    {
        $class = static::class;
        $secrets = ['the API key of bob' => self::$keys[$class]['bob'], 'the API key of carol' => self::$keys[$class]['carol'], 'the seeded password' => self::PASSWORD, 'a password hash' => '$2y$'];
        foreach (self::HANDLES as $handle) {
            if ($handle !== $own) {
                $secrets['the form token of ' . $handle . '\'s session'] = self::$tokens[$class][$handle];
                $secrets['the session id of ' . $handle] = substr(self::$cookies[$class][$handle], (int) strpos(self::$cookies[$class][$handle], '=') + 1);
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

    /** The file the table of answers is kept in. */
    protected static function matrixFixture(): string
    {
        return __DIR__ . '/fixtures/content-pages-matrix.txt';
    }

    /** The line at the top of the table file that says what the table records. */
    protected static function matrixHeading(): string
    {
        return '# Who is let into every page that edits, deletes or uploads content: the status, type and redirect each caller gets in each form (ContentPagesMatrixTest).';
    }

}
