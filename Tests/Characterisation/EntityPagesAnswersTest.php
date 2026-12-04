<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What the pages that edit, delete and react to any post answer, recorded from the pages as they are over HTTP on a site of the test's own (some requests
 * change it): the edit page of any post (`/edit/<id>`) for its owner, another member and an id no post has; the delete page of any post
 * (`/delete/<id>`); the delete of a post's file (`/attachment/<post>/<file>/`) by its owner, by another member, for a post that is not there and for a
 * file the post does not have; a like, a like and an unlike by a script, and a reply (`/annotation/post/`), for a post that is not there and by GET; the
 * share page with no address, with an address, with another site's page that is a post (an `h-entry`, a stand-in page) and asked to be a bookmark; the
 * profile edit page for its owner, another member, a visitor and a handle nobody has; and the place lookup with nothing to look up and with a place
 * (which the test's client refuses: no test uses the network); a like taken back by a second like, without a script; and, each checked to have changed no
 * post, the form-token POSTs of callers who may not change anything (a member the site lets read only, another member, a visitor's session) to the
 * edit, delete, file, annotation and share addresses. Where an answer redirects after a change, the page the browser loads next is recorded too
 * (`<case>-next`). The answers are `Tests/Characterisation/fixtures/answers/entity-pages/`, kept as the status, the headers and the page's `<main>`
 * (`RECORD_MAIN_ONLY`). The viewers are `PermalinkSiteCase`'s: Bob owns the posts, Carol is another member.
 *
 * Nothing in a recording moves with the clock: an annotation a request makes is given a fixed time and a key named after the case (written after the
 * request), and the key the site made for it from the time is replaced by a label in the answer to the request itself (`{annotation-1:<case>}`); a post a request changed is given its fixed `updated` back. A capture that
 * is verified runs the whole scenario on a second site of its own.
 */
final class EntityPagesAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'entity-pages';

    protected const RECORD_MAIN_ONLY = true;

    /** Every case, in the order the scenario makes them: case => the case of the page loaded next, or null. */
    private const CASES = [
        'edit-any-owner' => null,
        'edit-any-member' => null,
        'edit-any-missing' => null,
        'share-no-url' => null,
        'share-note' => null,
        'share-reply-page' => null,
        'share-event-page' => null,
        'share-type-bookmark' => null,
        'profile-edit-owner' => null,
        'profile-edit-member' => null,
        'profile-edit-visitor' => null,
        'profile-edit-missing' => null,
        'geocoder-no-query' => null,
        'geocoder-refused-by-the-test-client' => null,
        'annotation-get' => null,
        'annotation-missing-post' => null,
        'annotation-like' => 'annotation-like-next',
        'annotation-like-xhr' => null,
        'annotation-unlike-xhr' => null,
        'annotation-reply' => 'annotation-reply-next',
        'attachment-delete-member' => null,
        'attachment-delete-missing-post' => null,
        'attachment-delete-no-file' => 'attachment-delete-no-file-next',
        'attachment-delete-owner' => 'attachment-delete-owner-next',
        'delete-any-missing' => 'delete-any-missing-next',
        'delete-any-owner' => 'delete-any-owner-next',
        'annotation-unlike' => 'annotation-unlike-next',
        'edit-any-post-readonly' => null,
        'edit-any-post-member' => null,
        'share-post-readonly' => null,
        'delete-any-readonly' => null,
        'delete-any-member' => null,
        'delete-any-anonymous' => null,
        'attachment-delete-readonly' => null,
        'attachment-delete-anonymous' => null,
        'annotation-readonly' => null,
        'annotation-anonymous' => null,
    ];

    /** The cases in which a caller who may not change anything sends the session's form token: each is checked to have changed nothing. */
    private const REFUSED = [
        'edit-any-post-readonly', 'edit-any-post-member', 'share-post-readonly', 'delete-any-readonly', 'delete-any-member', 'delete-any-anonymous',
        'attachment-delete-readonly', 'attachment-delete-anonymous', 'annotation-readonly', 'annotation-anonymous',
    ];

    private const SHARE_WHY = 'the share page sends the member to the form of the kind of post that fits, at the form\'s own address, with what it found in the address\'s query (the legacy share page ran the content type\'s edit page inside itself, which a form that is a page of the site cannot be)';

    private const SHARE_POST_WHY = 'a POST to the share address is the legacy router\'s 404 page (the share page is a link to follow: the legacy page answered the POST with a redirect home); nothing is stored';

    private const LOOKUP_WHY = 'a place lookup is made only for a script\'s GET (this request is a plain navigation, which asks no one and is answered with nothing), where the legacy page asked the geocoding server for any GET and printed `false` as HTML';

    private const POST_EDIT_WHY = 'a POST to the edit address of any post is the legacy router\'s 404 page (the address is a form to read: the legacy page answered the POST with a redirect home); the post is not changed';

    private const STARS_WHY = 'a script\'s like or unlike is answered with the number of likes and its words and nothing else, as `application/json` with `nosniff` (the legacy page drew the whole JSON shell: the member\'s own profile, the messages and the cross-origin headers, which the script that reads it never used)';

    private const MISSING_DELETE_WHY = 'a delete of an id that names no post is sent home with no message, as a delete of a post the member may not read is (the legacy page told the two apart, so an id told the member whether a post of that id exists)';

    /** The cases that answer differently ON PURPOSE (case => reason): each is held to `SHARED` (a share) or to the JSON of the lookup, not to its recording. */
    protected const CHANGED = [
        'share-no-url' => self::SHARE_WHY,
        'share-note' => self::SHARE_WHY,
        'share-reply-page' => self::SHARE_WHY,
        'share-event-page' => self::SHARE_WHY,
        'share-type-bookmark' => self::SHARE_WHY,
        'share-post-readonly' => self::SHARE_POST_WHY,
        'geocoder-refused-by-the-test-client' => self::LOOKUP_WHY,
        'edit-any-post-readonly' => self::POST_EDIT_WHY,
        'edit-any-post-member' => self::POST_EDIT_WHY,
        'delete-any-missing-next' => self::MISSING_DELETE_WHY,
        'annotation-like-xhr' => self::STARS_WHY,
        'annotation-unlike-xhr' => self::STARS_WHY,
    ];

    /** Where each share of CHANGED sends the member now, and what the form it sends them to holds. */
    private const SHARED = [
        'share-no-url' => ['status/edit?body=+&hidenav=&sharing=1&share_type=note', 'name="body"'],
        'share-note' => ['status/edit?body=A+page+worth+sharing+https%3A%2F%2Fexample.org%2Fshared-page&share_url=https%3A%2F%2Fexample.org%2Fshared-page&hidenav=&sharing=1&share_type=note', 'A page worth sharing https://example.org/shared-page'],
        'share-event-page' => ['rsvp/edit?url=http%3A%2F%2F93.184.216.34%2Fentity-pages-event-page&share_url=http%3A%2F%2F93.184.216.34%2Fentity-pages-event-page&hidenav=&sharing=1&share_type=rsvp', 'value="http://93.184.216.34/entity-pages-event-page"'],
        'share-type-bookmark' => ['like/edit?url=https%3A%2F%2Fexample.org%2Fa-bookmark&share_url=https%3A%2F%2Fexample.org%2Fa-bookmark&hidenav=&sharing=1&share_type=bookmark', 'value="https://example.org/a-bookmark"'],
        'share-reply-page' => ['status/edit?url=http%3A%2F%2F93.184.216.34%2Fentity-pages-reply-page&share_url=http%3A%2F%2F93.184.216.34%2Fentity-pages-reply-page&hidenav=&sharing=1&share_type=reply', 'value="http://93.184.216.34/entity-pages-reply-page"'],
    ];

    /** Bob's public note, his note for the members and his photo, and the photo's file (`PermalinkSiteCase`). */
    private const NOTE = '00000000000040008000000000000041';

    private const SITE_NOTE = '00000000000040008000000000000042';

    private const PHOTO = '00000000000040008000000000000063';

    private const PHOTO_FILE = '00000000000040008000000000000013';

    /** Bob's photo for the members, which has the same file. */
    private const SITE_PHOTO = '0000000000004000800000000000006a';

    /** A note of Bob's the scenario deletes, with a fixed id. */
    private const DISPOSABLE = '00000000000040008000000000000051';

    /** An id no post or file has. */
    private const MISSING = '0000000000004000800000000000fff2';

    /** The page of another site that is a post, as that site serves it. */
    private const REMOTE = 'http://93.184.216.34/entity-pages-reply-page';

    /** The page of another site that is an event. */
    private const REMOTE_EVENT = 'http://93.184.216.34/entity-pages-event-page';

    /** @var array<string, list<string>> the keys of the annotations the scenario has made, by the case that made them */
    private array $annotations = [];

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    protected static function passes(): int
    {
        return 1;
    }

    /**
     * Catches: a moved page that lets another member edit or delete a post or its file, answers a missing post differently, changes what a like, an unlike
     * or a reply does and where it sends the member, fills the share form differently, opens the profile form to someone else, or answers the place lookup
     * differently.
     */
    public function testWhatTheEntityPagesDo(): void
    {
        $failures = $this->scenario();
        if (getenv('IDNO_TEST_CAPTURE_GOLDENS') === 'verify') {
            // the second recording of each case, on a site of its own: the scenario changes the site
            $this->tearDown();
            $this->setUp();
            $this->annotations = [];
            $failures = [...$failures, ...$this->scenario()];
        }
        $this->assertSame([], $failures, implode("\n\n", $failures));
    }

    /** @return list<string> each case that did not answer as recorded (the others still run) */
    private function scenario(): array
    {
        $failures = [];
        $paths = $this->seedPermalinkContent();
        $this->seedReadOnlyMember();
        $this->disposableNote();
        $this->site()->request('PUT', '/_test/remote/entity-pages-reply-page', [], '<!doctype html><html><head><title>A post elsewhere</title></head><body>'
        . '<div class="h-entry"><a class="p-author h-card" href="https://example.org/erin">Erin</a><p class="e-content p-name">Erin writes a post worth answering.</p></div></body></html>');
        $this->site()->request('PUT', '/_test/remote/entity-pages-event-page', [], '<!doctype html><html><head><title>An event elsewhere</title></head><body>'
        . '<div class="h-event"><a class="p-name u-url" href="http://93.184.216.34/entity-pages-event-page">Meetup</a></div></body></html>');
        $note = $this->uuidOf(self::NOTE);
        $siteNote = $this->uuidOf(self::SITE_NOTE);
        $photoAddress = $this->baseUrl() . ltrim((string) $paths['bob-photo'], '/');
        foreach (array_keys(self::CASES) as $case) {
            try {
                $this->doCase($case, $paths, $note, $siteNote, $photoAddress);
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                $failures[] = $case . ': ' . $e->getMessage();
            }
        }

        return $failures;
    }

    /** @param array<string, mixed> $paths */
    private function doCase(string $case, array $paths, string $note, string $siteNote, string $photoAddress): void
    {
        $before = in_array($case, self::REFUSED, true) ? $this->entitiesFingerprint() : null;
        $response = match ($case) {
            'edit-any-owner' => $this->ask('GET', '/edit/' . self::NOTE, 'owner'),
            'edit-any-member' => $this->ask('GET', '/edit/' . self::NOTE, 'member'),
            'edit-any-missing' => $this->ask('GET', '/edit/' . self::MISSING, 'owner'),
            'share-no-url' => $this->ask('GET', '/share/', 'owner'),
            'share-note' => $this->ask('GET', '/share/?share_url=' . rawurlencode('https://example.org/shared-page') . '&share_title=' . rawurlencode('A page worth sharing'), 'owner'),
            'share-reply-page' => $this->ask('GET', '/share/?share_url=' . rawurlencode(self::REMOTE), 'owner'),
            'share-event-page' => $this->ask('GET', '/share/?share_url=' . rawurlencode(self::REMOTE_EVENT), 'owner'),
            'share-type-bookmark' => $this->ask('GET', '/share/?share_type=bookmark&share_url=' . rawurlencode('https://example.org/a-bookmark'), 'owner'),
            'profile-edit-owner' => $this->ask('GET', '/profile/bob/edit/', 'owner'),
            'profile-edit-member' => $this->ask('GET', '/profile/bob/edit/', 'member'),
            'profile-edit-visitor' => $this->ask('GET', '/profile/bob/edit/', 'visitor'),
            'profile-edit-missing' => $this->ask('GET', '/profile/nobody-has-this-handle/edit/', 'owner'),
            'geocoder-no-query' => $this->ask('GET', '/service/geo/geocoder/', 'owner'),
            'geocoder-refused-by-the-test-client' => $this->ask('GET', '/service/geo/geocoder/?lat=51.5033&long=-0.1195', 'owner'),
            'annotation-get' => $this->ask('GET', '/annotation/post/', 'member', ['Referer' => $this->baseUrl() . 'somewhere/else']),
            'annotation-missing-post' => $this->ask('POST', '/annotation/post/', 'member', [], ['object' => 'https://fixture.example/view/' . self::MISSING, 'type' => 'reply', 'body' => 'Hello?'], true),
            'annotation-like' => $this->ask('POST', '/annotation/post/', 'member', [], ['object' => $note, 'type' => 'like'], true),
            'annotation-like-xhr' => $this->ask('POST', '/annotation/post/', 'member', ['X-Requested-With' => 'XMLHttpRequest'], ['object' => $siteNote, 'type' => 'like'], true),
            'annotation-unlike-xhr' => $this->ask('POST', '/annotation/post/', 'member', ['X-Requested-With' => 'XMLHttpRequest'], ['object' => $siteNote, 'type' => 'like'], true),
            'annotation-reply' => $this->ask('POST', '/annotation/post/', 'member', [], ['object' => $note, 'type' => 'reply', 'body' => 'Carol answers Bob\'s note.'], true),
            'attachment-delete-member' => $this->ask('POST', '/attachment/' . self::PHOTO . '/' . self::PHOTO_FILE . '/', 'member', ['Referer' => $photoAddress], [], true),
            'attachment-delete-missing-post' => $this->ask('POST', '/attachment/' . self::MISSING . '/' . self::PHOTO_FILE . '/', 'owner', ['Referer' => $photoAddress], [], true),
            'attachment-delete-no-file' => $this->ask('POST', '/attachment/' . self::PHOTO . '/' . self::MISSING . '/', 'owner', ['Referer' => $photoAddress], [], true),
            'attachment-delete-owner' => $this->ask('POST', '/attachment/' . self::PHOTO . '/' . self::PHOTO_FILE . '/', 'owner', ['Referer' => $photoAddress], [], true),
            'delete-any-missing' => $this->ask('POST', '/delete/' . self::MISSING, 'owner', ['Referer' => $this->baseUrl()], [], true),
            'delete-any-owner' => $this->ask('POST', '/delete/' . self::DISPOSABLE, 'owner', ['Referer' => $this->baseUrl()], [], true),
            'annotation-unlike' => $this->ask('POST', '/annotation/post/', 'member', [], ['object' => $note, 'type' => 'like'], true),
            'edit-any-post-readonly' => $this->ask('POST', '/edit/' . self::NOTE, 'readonly', [], ['body' => 'Dora rewrites Bob\'s note.'], true),
            'edit-any-post-member' => $this->ask('POST', '/edit/' . self::NOTE, 'member', [], ['body' => 'Carol rewrites Bob\'s note.'], true),
            'share-post-readonly' => $this->ask('POST', '/share/', 'readonly', [], ['share_url' => 'https://example.org/shared-page'], true),
            'delete-any-readonly' => $this->ask('POST', '/delete/' . self::NOTE, 'readonly', ['Referer' => $this->baseUrl()], [], true),
            'delete-any-member' => $this->ask('POST', '/delete/' . self::NOTE, 'member', ['Referer' => $this->baseUrl()], [], true),
            'delete-any-anonymous' => $this->ask('POST', '/delete/' . self::NOTE, 'anonymous', ['Referer' => $this->baseUrl()], [], true),
            'attachment-delete-readonly' => $this->ask('POST', '/attachment/' . self::SITE_PHOTO . '/' . self::PHOTO_FILE . '/', 'readonly', ['Referer' => $photoAddress], [], true),
            'attachment-delete-anonymous' => $this->ask('POST', '/attachment/' . self::SITE_PHOTO . '/' . self::PHOTO_FILE . '/', 'anonymous', ['Referer' => $photoAddress], [], true),
            'annotation-readonly' => $this->ask('POST', '/annotation/post/', 'readonly', [], ['object' => $note, 'type' => 'reply', 'body' => 'Dora answers.'], true),
            'annotation-anonymous' => $this->ask('POST', '/annotation/post/', 'anonymous', [], ['object' => $note, 'type' => 'like'], true),
        };
        if ($before !== null) {
            $this->assertSame($before, $this->entitiesFingerprint(), $case . ': nothing is created, changed or deleted');
        }
        // what a request changed is given its fixed times back, and the keys of the annotations it made their labels
        foreach ($this->settle($case) as $key) {
            $this->annotations[$case][] = $key;
        }
        $this->recordLabelled($case, $response);
        $next = self::CASES[$case];
        if ($next !== null) {
            $location = (string) $response->header('Location');
            $this->assertStringStartsWith($this->baseUrl(), $location, $case . ' redirects within the site');
            $viewer = str_starts_with($case, 'annotation') ? 'member' : 'owner';
            $this->recordLabelled($next, $this->ask('GET', '/' . substr($location, strlen($this->baseUrl())), $viewer));
        }
    }

    /** A share in CHANGED is a redirect to the status form, which holds what was shared. */
    private function assertSharedToTheForm(string $case, SiteResponse $response): void
    {
        [$address, $holds] = self::SHARED[$case];
        $this->assertSame(302, $response->status, $case);
        $this->assertSame($this->baseUrl() . $address, $response->header('Location'), $case);
        $form = $this->ask('GET', '/' . $address, 'owner');
        $this->assertSame(200, $form->status, $case . ': the form it sends the member to');
        $this->assertStringContainsString($holds, $form->body, $case . ': the form holds what was shared');
    }

    /**
     * One request by a viewer, with the session's form token in the body when asked.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $fields
     */
    private function ask(string $method, string $path, string $viewer, array $headers = [], array $fields = [], bool $withToken = false): SiteResponse
    {
        if ($withToken) {
            $fields = ['__bTk' => $this->tokenOf($viewer)] + $fields;
        }

        return $this->site()->request($method, $path, $this->asViewer($viewer, $headers), $method === 'GET' ? null : $fields);
    }

    /** Records an answer with each annotation key the scenario made replaced by its label, and checks none is left. */
    private function recordLabelled(string $case, SiteResponse $response): void
    {
        $swaps = [];
        foreach ($this->annotations as $maker => $keys) {
            foreach ($keys as $n => $key) {
                $swaps[$key] = '{annotation-' . ($n + 1) . ':' . $maker . '}';
            }
        }
        $xhr = str_ends_with($case, '-xhr');
        $swap = static function (string $text) use ($swaps, $xhr): string {
            // the address of an annotation in a delete link is base64 (the page normaliser decodes it to show it): its key is replaced inside it
            $text = (string) preg_replace_callback('/([?&]permalink=)([A-Za-z0-9+\/]{16,}={0,2})/', static fn (array $m): string => $m[1] . base64_encode(strtr((string) base64_decode($m[2]), $swaps)), $text);
            if ($xhr) {
                // the legacy router dates a script's answer with the time of the request
                $text = (string) preg_replace('/^(last-modified:).*$/mi', '$1 {the time of the request}', $text);
            }

            return strtr($text, $swaps);
        };
        $labelled = new SiteResponse($response->status, array_map($swap, $response->headers), $swap($response->body), array_map($swap, $response->lines));
        foreach (array_keys($swaps) as $key) {
            $this->assertStringNotContainsString($key, $labelled->body . implode("\n", $labelled->lines), $case . ': an annotation\'s key is replaced by its label everywhere');
        }
        if (array_key_exists($case, self::CHANGED)) {
            if (str_starts_with($case, 'edit-any-post-') || $case === 'share-post-readonly') {
                $this->assertSame(404, $labelled->status, $case);
            } elseif (str_starts_with($case, 'annotation-')) {
                // the script's like (first 1 star, then taken away: 0 stars): the two numbers the page's script reads and nothing else
                $this->assertSame(200, $labelled->status, $case);
                $this->assertSame('application/json', $labelled->header('Content-Type'), $case);
                $this->assertSame('nosniff', $labelled->header('X-Content-Type-Options'), $case);
                $likes = $case === 'annotation-like-xhr' ? 1 : 0;
                $this->assertSame(['number' => $likes, 'text' => $likes . ($likes === 1 ? ' star' : ' stars')], json_decode(trim($labelled->body), true), $case . ': only what the script reads');
            } elseif ($case === 'delete-any-missing-next') {
                $this->assertSame(200, $labelled->status, $case);
                $this->assertStringNotContainsString('idno-message', $labelled->body, $case . ': no word about the id');
            } elseif ($case === 'geocoder-refused-by-the-test-client') {
                $this->assertSame(200, $labelled->status);
                $this->assertSame('', $labelled->body, 'a plain navigation asks no one for a place');
            } else {
                $this->assertSharedToTheForm($case, $labelled);
            }
        }
        $this->assertRecordedAnswer(self::GROUP, $case, $labelled);
    }

    /**
     * Gives Bob's posts the scenario changes their fixed `updated` back, and each annotation made since the seeding a fixed time and a key named after
     * the case that made it (the site makes a key from the second and the words, so two likes made in one second on two posts have one key); returns
     * the keys (the part after `/annotations/`) the site gave them, which only the answer to the request itself can hold.
     *
     * @return list<string>
     */
    private function settle(string $case): array
    {
        $keys = $this->runInSite(str_replace(['%IDS%', '%CASE%'], ["['" . implode("', '", [self::NOTE, self::SITE_NOTE, self::PHOTO]) . "']", $case], <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $made = [];
        foreach (%IDS% as $id) {
            $record = $store->findById('entities', $id);
            if ($record === null) {
                continue;
            }
            foreach ((array) ($record['annotations'] ?? []) as $kind => $list) {
                $renamed = [];
                foreach ((array) $list as $key => $annotation) {
                    if (is_array($annotation) && (int) ($annotation['time'] ?? 0) > (int) strtotime('2026-05-01 00:00:00 UTC')) {
                        $annotation['time'] = (int) strtotime('2026-04-02 12:00:00 UTC');
                        $made[] = substr((string) $key, (int) strrpos((string) $key, '/') + 1);
                        $fixed = substr((string) $key, 0, (int) strrpos((string) $key, '/') + 1) . md5('%CASE%-' . count($made));
                        if (($annotation['permalink'] ?? null) === $key) {
                            $annotation['permalink'] = $fixed;
                        }
                        $key = $fixed;
                    }
                    $renamed[$key] = $annotation;
                }
                $record['annotations'][$kind] = $renamed;
            }
            $record['updated'] = (int) strtotime('2026-03-20 12:00:00 UTC');
            $store->save('entities', $record);
        }

        return $made;
        PHP));
        $this->assertIsArray($keys);

        return $keys;
    }

    private function uuidOf(string $id): string
    {
        $uuid = $this->runInSite('$r = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById("entities", ' . $this->literal($id) . '); return $r["uuid"] ?? null;');
        $this->assertIsString($uuid);

        return $uuid;
    }

    /** Writes the note of Bob's that the scenario deletes, with fixed id, slug and times. */
    private function disposableNote(): void
    {
        $saved = $this->runInSite(<<<'PHP'
        $bob = \Idno\Entities\User::getByHandle('bob');
        $note = new \IdnoPlugins\Status\Status();
        $note->_id = '00000000000040008000000000000051';
        $note->body = 'Bob writes a note to be deleted.';
        $note->setOwner($bob);
        $note->setAccess('PUBLIC');
        $note->setPublishStatus('published');
        $note->created = (int) strtotime('2025-11-16 12:00:00 UTC');
        $note->setSlugResilient('Bob writes a note to be deleted.');
        if (!$note->save(true)) {
            return false;
        }
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', (string) $note->getID());
        $record['updated'] = (int) strtotime('2026-03-20 12:00:00 UTC');
        $store->save('entities', $record);

        return true;
        PHP);
        $this->assertTrue($saved);
    }
}
