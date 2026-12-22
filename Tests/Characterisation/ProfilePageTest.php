<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A member's profile page (`/profile/<handle>` and its friendly content paths) over HTTP on an open site: whose posts each viewer is shown in each form,
 * what a handle nobody has answers, which spellings of the address name the profile, and what the page costs the database. How the page reads its handle,
 * friendly path and offset, and that it never answers a conditional request with a 304, is held by `Tests\Unit\Http\Controller\Profile\ProfileControllerTest`;
 * a private site's profile by `PrivateSiteProfileTest`; the actor document by `ActivityPubTest`.
 *
 * The profiles are Ada's (an administrator, with the golden site's posts of every type), Bob's (a member with a post of every state a viewer's rights differ
 * by) and Carol's (a member who owns nothing). The viewers are `visitor`, `member` (Carol), `owner` (Bob) and `admin` (Ada).
 */
final class ProfilePageTest extends ProfileSiteCase
{
    protected const SHARED_SITE = true;

    /** The most statements a visitor's GET of Ada's profile may send, once a first request has warmed what a process keeps. */
    private const MOST_STATEMENTS = 38;

    /** Bob's post of each state: words only it holds, and the viewers who may read it on his profile. */
    private const POSTS = [
        'public' => ['Bob publishes a note anyone can read', ['visitor', 'member', 'owner', 'admin']],
        'members' => ['Bob writes a note for the members of the site', ['member', 'owner', 'admin']],
        'owner' => ['Bob keeps a note to himself', ['owner', 'admin']],
        'draft' => ['Bob has a draft he has not published', []],
    ];

    /** The file the statements of a request are written to, for the class's second server. */
    private static string $statementLog = '';

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('ProfilePageTest records no answer.');
    }

    public static function tearDownAfterClass(): void
    {
        try {
            if (self::$statementLog !== '' && is_file(self::$statementLog)) {
                unlink(self::$statementLog);
            }
            self::$statementLog = '';
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function seedSharedSite(): void
    {
        $this->seedProfiles();
    }

    /** A post the viewer may not read that one form of the profile gave away (the feed, the Markdown, the data) would be published to whoever asked that way. */
    public function testAProfileShowsEachViewerThePostsTheyMayReadAndNoDraft(): void
    {
        foreach (['visitor', 'member', 'owner', 'admin'] as $viewer) {
            foreach (['/profile/bob' => ['html', 'json', 'markdown', 'rss'], '/profile/bob/all' => ['html', 'json']] as $address => $forms) {
                foreach ($forms as $form) {
                    [$path, $headers] = self::form($address, $form);
                    $answer = $this->site()->request('GET', $path, $this->asViewer($viewer, $headers));
                    $why = $address . ' for ' . $viewer . ' as ' . $form;
                    $this->assertSame(200, $answer->status, $why);
                    foreach (self::POSTS as $state => [$words, $readers]) {
                        $this->assertSame(in_array($viewer, $readers, true), str_contains($answer->body, $words), $why . ': the ' . $state . ' post');
                    }
                }
            }
        }
        // a signed request is answered as its member
        $answer = $this->site()->request('GET', '/profile/bob?_t=json', self::signedHeadersFor('bob', $this->bobsKey(), '/profile/bob?_t=json'));
        $this->assertStringContainsString(self::POSTS['owner'][0], $answer->body, 'a signed request of the owner');
        $this->assertStringNotContainsString(self::POSTS['draft'][0], $answer->body, 'a signed request of the owner');
    }

    /** Catches: a friendly path that lists posts of another kind than the one it names. */
    public function testAFriendlyPathListsOnlyItsKind(): void
    {
        $notes = $this->site()->request('GET', '/profile/bob/notes', $this->asViewer('owner'));
        $this->assertSame(200, $notes->status);
        $this->assertStringContainsString(self::POSTS['public'][0], $notes->body, 'the notes are listed under notes');
        $photos = $this->site()->request('GET', '/profile/bob/photos', $this->asViewer('owner'));
        $this->assertSame(200, $photos->status);
        $this->assertStringNotContainsString(self::POSTS['public'][0], $photos->body, 'no note is listed under photos');
    }

    /** The profile is the account's actor to a server that asks for ActivityPub at the profile's own address. */
    public function testAProfileAskedForAsActivityPubIsTheActor(): void
    {
        foreach (['ada' => 'visitor', 'bob' => 'visitor', 'carol' => 'member'] as $handle => $viewer) {
            [$path, $headers] = self::form('/profile/' . $handle, 'accept-activitypub');
            $answer = $this->site()->request('GET', $path, $this->asViewer($viewer, $headers));
            $this->assertSame(200, $answer->status, $handle);
            $this->assertSame('application/activity+json', trim(explode(';', (string) $answer->header('Content-Type'))[0]), $handle);
            $this->assertStringContainsStringIgnoringCase('accept', (string) $answer->header('Vary'), $handle);
            $this->assertSame('Person', $answer->json()['type'] ?? null, $handle);
        }
    }

    /**
     * Catches: a handle nobody has drawn as an empty profile, an account's record id taken for its handle, or a spelling of a handle that is the profile
     * not reaching it; and a method no page takes changing the account.
     */
    public function testWhichAddressesNameAProfile(): void
    {
        $ids = $this->seedProfiles()['ids'];
        $statuses = [
            '/profile/nobody-has-this-handle' => 404,
            '/profile/nobody-has-this-handle?_t=json' => 404,
            '/profile/nobody-has-this-handle?_t=markdown' => 404,
            '/profile/nobody-has-this-handle/all' => 404,
            '/profile/' . $ids['ada'] => 404,
            '/profile/ada.md' => 404,
            '/profile/' => 404,
            '/profile' => 404,
            '/profile/ada/123' => 404,
            '/profile/%FF' => 404,
            '/profile/%00' => 404,
            '/profile/ada%20x' => 404,
            '/profile/ADA' => 200,
            '/profile/ada/' => 200,
            '/profile/%61da' => 200,
            '/profile/ada?_t=nonesuch' => 200,
            '/profile/ada?_t[]=json' => 200,
        ];
        foreach (['visitor', 'admin'] as $viewer) {
            foreach ($statuses as $path => $status) {
                $answer = $this->site()->request('GET', $path, $this->asViewer($viewer));
                $this->assertSame($status, $answer->status, $path . ' for ' . $viewer);
                if ($status === 200) {
                    $this->assertStringContainsString('h-card', $answer->body, $path . ' for ' . $viewer . ' is the profile');
                }
            }
        }
        foreach (['PUT', 'PATCH'] as $method) {
            $this->assertSame(404, $this->site()->request($method, '/profile/ada', [], ['name' => 'Ada Renamed'])->status, $method);
        }
        $this->assertSame('Ada Admin', $this->runInSite('return \Idno\Entities\User::getByHandle(\'ada\')->getTitle();'), 'nothing renamed the account');
    }

    /** Catches: a change that makes a visitor's GET of a profile send more database statements than it does now. */
    public function testAVisitorsGetOfAProfileSendsNoMoreStatementsThanItDoes(): void
    {
        self::$statementLog = self::$statementLog !== '' ? self::$statementLog : sys_get_temp_dir() . '/idno-profile-statements-' . bin2hex(random_bytes(6));
        touch(self::$statementLog);
        $server = $this->startExtraServer(['IDNO_TEST_STATEMENT_LOG' => self::$statementLog]);
        $client = new HttpSiteClient($server);

        $this->assertSame(200, $client->request('GET', '/profile/ada')->status, 'a first request, which is not counted');
        file_put_contents(self::$statementLog, '');
        $this->assertSame(200, $client->request('GET', '/profile/ada')->status);
        $count = count(array_filter(explode("\n", (string) file_get_contents(self::$statementLog))));
        $this->assertGreaterThan(0, $count, 'the statements were logged');
        $this->assertLessThanOrEqual(self::MOST_STATEMENTS, $count);
    }
}
