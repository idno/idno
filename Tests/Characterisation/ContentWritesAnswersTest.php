<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\RecordedAnswers;

/**
 * What each content type's form does when it is posted, recorded from the pages as they are over HTTP on a site of the test's own (the requests change
 * it): for each of the status update, the reply, the article, the photo, the audio or video post, the bookmark, the check-in, the event and the RSVP, a
 * new post published and saved as a draft, a form that cannot be saved, an edit of Bob's post of that type, a POST to an edit address whose id names no
 * post, a new post made by a signed request, and Bob deleting his post; and a few cases of their own (a note that starts with `@`, a photo too large and
 * one of two files that is no picture, the bookmark form filled from the address of a page). Each answer that redirects is followed by the page the browser
 * loads next (`<case>-next`). The answers are `Tests/Characterisation/fixtures/answers/content-writes/`, kept as the status, the headers and the page's
 * `<main>` (`RECORD_MAIN_ONLY`). Every case name is a literal of CASES. The member is Bob (`owner`), signed in, with his session's form token.
 *
 * Nothing in a recording moves with the clock or the random ids: a post a request makes is given a fixed `created` and `updated` (written after the
 * request, before the next page is loaded), and its id, uuid, slug, address and the ids of its files are replaced by labels (`{post-id}`, `{post-uuid}`,
 * `{post-slug}`, `{post-address}`, `{file-1}`...) in each answer about it; the answer is checked to hold none of them again. A capture that is verified
 * runs the whole scenario on a second site of its own.
 */
final class ContentWritesAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'content-writes';

    protected const RECORD_MAIN_ONLY = true;

    /**
     * Every case, in the order the scenario makes them: case => [content type segment, what is done, the case of the page loaded next or null].
     */
    private const CASES = [
        'status-create' => ['status', 'create', 'status-create-next'],
        'status-create-draft' => ['status', 'draft', 'status-create-draft-next'],
        'status-save-refused' => ['status', 'refused', 'status-save-refused-next'],
        'status-edit-stored' => ['status', 'edit', 'status-edit-stored-next'],
        'status-edit-missing' => ['status', 'missing', 'status-edit-missing-next'],
        'status-create-signed' => ['status', 'signed', null],
        'status-at-note' => ['status', 'at-note', 'status-at-note-next'],
        'status-delete-owner' => ['status', 'delete', 'status-delete-owner-next'],
        'reply-create' => ['reply', 'create', 'reply-create-next'],
        'reply-create-draft' => ['reply', 'draft', 'reply-create-draft-next'],
        'reply-save-refused' => ['reply', 'refused', 'reply-save-refused-next'],
        'reply-edit-stored' => ['reply', 'edit', 'reply-edit-stored-next'],
        'reply-edit-missing' => ['reply', 'missing', 'reply-edit-missing-next'],
        'reply-create-signed' => ['reply', 'signed', null],
        'reply-delete-owner' => ['reply', 'delete', 'reply-delete-owner-next'],
        'entry-create' => ['entry', 'create', 'entry-create-next'],
        'entry-create-draft' => ['entry', 'draft', 'entry-create-draft-next'],
        'entry-save-refused' => ['entry', 'refused', 'entry-save-refused-next'],
        'entry-edit-stored' => ['entry', 'edit', 'entry-edit-stored-next'],
        'entry-edit-missing' => ['entry', 'missing', 'entry-edit-missing-next'],
        'entry-create-signed' => ['entry', 'signed', null],
        'entry-delete-owner' => ['entry', 'delete', 'entry-delete-owner-next'],
        'photo-create' => ['photo', 'create', 'photo-create-next'],
        'photo-create-draft' => ['photo', 'draft', 'photo-create-draft-next'],
        'photo-save-refused' => ['photo', 'refused', 'photo-save-refused-next'],
        'photo-too-large-refused' => ['photo', 'too-large', 'photo-too-large-refused-next'],
        'photo-one-bad-file-refused' => ['photo', 'bad-file', 'photo-one-bad-file-refused-next'],
        'photo-edit-stored' => ['photo', 'edit', 'photo-edit-stored-next'],
        'photo-edit-missing' => ['photo', 'missing', 'photo-edit-missing-next'],
        'photo-create-signed' => ['photo', 'signed', null],
        'photo-delete-owner' => ['photo', 'delete', 'photo-delete-owner-next'],
        'media-create' => ['media', 'create', 'media-create-next'],
        'media-save-refused' => ['media', 'refused', 'media-save-refused-next'],
        'media-edit-stored' => ['media', 'edit', 'media-edit-stored-next'],
        'media-edit-missing' => ['media', 'missing', 'media-edit-missing-next'],
        'media-create-signed' => ['media', 'signed', null],
        'media-delete-owner' => ['media', 'delete', 'media-delete-owner-next'],
        'like-form-with-url' => ['like', 'form-with-url', null],
        'like-create' => ['like', 'create', 'like-create-next'],
        'like-create-draft' => ['like', 'draft', 'like-create-draft-next'],
        'like-save-refused' => ['like', 'refused', 'like-save-refused-next'],
        'like-edit-stored' => ['like', 'edit', 'like-edit-stored-next'],
        'like-edit-missing' => ['like', 'missing', 'like-edit-missing-next'],
        'like-create-signed' => ['like', 'signed', null],
        'like-delete-owner' => ['like', 'delete', 'like-delete-owner-next'],
        'checkin-create' => ['checkin', 'create', 'checkin-create-next'],
        'checkin-create-draft' => ['checkin', 'draft', 'checkin-create-draft-next'],
        'checkin-save-refused' => ['checkin', 'refused', 'checkin-save-refused-next'],
        'checkin-edit-stored' => ['checkin', 'edit', 'checkin-edit-stored-next'],
        'checkin-edit-missing' => ['checkin', 'missing', 'checkin-edit-missing-next'],
        'checkin-create-signed' => ['checkin', 'signed', null],
        'checkin-delete-owner' => ['checkin', 'delete', 'checkin-delete-owner-next'],
        'event-create' => ['event', 'create', 'event-create-next'],
        'event-create-draft' => ['event', 'draft', 'event-create-draft-next'],
        'event-save-refused' => ['event', 'refused', 'event-save-refused-next'],
        'event-edit-stored' => ['event', 'edit', 'event-edit-stored-next'],
        'event-edit-missing' => ['event', 'missing', 'event-edit-missing-next'],
        'event-create-signed' => ['event', 'signed', null],
        'event-delete-owner' => ['event', 'delete', 'event-delete-owner-next'],
        'rsvp-create' => ['rsvp', 'create', 'rsvp-create-next'],
        'rsvp-save-refused' => ['rsvp', 'refused', 'rsvp-save-refused-next'],
        'rsvp-edit-stored' => ['rsvp', 'edit', 'rsvp-edit-stored-next'],
        'rsvp-edit-missing' => ['rsvp', 'missing', 'rsvp-edit-missing-next'],
        'rsvp-create-signed' => ['rsvp', 'signed', null],
        'rsvp-delete-owner' => ['rsvp', 'delete', 'rsvp-delete-owner-next'],
    ];

    /** The content type of each segment's posts, and the name of Bob's post of that type among the seeded paths (`PermalinkSiteCase`). */
    private const TYPES = [
        'status' => ['00000000000040008000000000000041', 'bob-public'],
        'reply' => ['00000000000040008000000000000061', 'bob-reply'],
        'entry' => ['00000000000040008000000000000062', 'bob-article'],
        'photo' => ['00000000000040008000000000000063', 'bob-photo'],
        'media' => ['00000000000040008000000000000064', 'bob-media'],
        'like' => ['00000000000040008000000000000065', 'bob-bookmark'],
        'checkin' => ['00000000000040008000000000000066', 'bob-checkin'],
        'event' => ['00000000000040008000000000000067', 'bob-event'],
        'rsvp' => ['00000000000040008000000000000068', 'bob-rsvp'],
    ];

    /** An id no post has. */
    private const MISSING = '0000000000004000800000000000fff1';

    /** The boundary of the multipart bodies the photo and media forms send. */
    private const BOUNDARY = '----idno-content-form-boundary';

    /** A picture of one pixel (PNG). */
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

    /** The page the bookmark form is filled from, as another site serves it. */
    private const REMOTE = 'http://93.184.216.34/content-writes-bookmark';

    /** @var int the posts the scenario has made so far on this site (each is given its own fixed time) */
    private int $made = 0;

    /** @var array<string, array<string, string>> the labels of each post the scenario has made, by the case that made it */
    private array $posts = [];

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

    /** A small limit on one uploaded file, so that a photo too large is a file of a few kilobytes. */
    protected function siteIni(): array
    {
        return parent::siteIni() + ['upload_max_filesize' => '16K', 'post_max_size' => '8M'];
    }

    protected static function passes(): int
    {
        return 1;
    }

    /**
     * Catches: a moved form that publishes, saves a draft, refuses, edits, deletes or answers a signed request differently from the legacy page, or
     * leaves a different message or post behind for the page the browser loads next.
     */
    public function testWhatEachFormDoesForEachContentType(): void
    {
        $this->scenario();
        if (getenv('IDNO_TEST_CAPTURE_GOLDENS') === 'verify') {
            // the second recording of each case, on a site of its own: the scenario changes the site
            $this->tearDown();
            $this->setUp();
            $this->made = 0;
            $this->posts = [];
            $this->scenario();
        }
    }

    private function scenario(): void
    {
        $paths = $this->seedPermalinkContent();
        $this->site()->request('PUT', '/_test/remote/content-writes-bookmark', [], "<!doctype html><html><head><title>Bob's remote find</title></head><body><p>A page worth keeping.</p></body></html>");
        foreach (self::CASES as $case => [$segment, $action, $next]) {
            $this->doCase($case, $segment, $action, $next, $paths);
        }
    }

    /** @param array<string, mixed> $paths */
    private function doCase(string $case, string $segment, string $action, ?string $next, array $paths): void
    {
        [$id, $name] = self::TYPES[$segment];
        $owner = ['Cookie' => (string) $this->viewerCookie('owner')];
        if ($action === 'form-with-url') {
            $this->record($case, 'GET', '/' . $segment . '/edit/?url=' . rawurlencode(self::REMOTE), [], 'owner');

            return;
        }
        $address = match ($action) {
            'edit' => '/' . $segment . '/edit/' . $id,
            'missing' => '/' . $segment . '/edit/' . self::MISSING,
            'delete' => '/' . $segment . '/delete/' . $id,
            default => '/' . $segment . '/edit/',
        };
        [$headers, $body] = $this->filledForm($segment, $action);
        if ($action === 'signed') {
            $headers += self::signedHeadersFor('bob', $this->bobsKey(), $address);
        } else {
            $headers += $owner;
        }
        if ($action === 'delete') {
            $headers['Referer'] = $this->baseUrl() . ltrim((string) $paths[$name], '/');
        }
        $response = $this->site()->request('POST', $address, $headers, $body);
        // a post the request made gets its fixed time now, and its labels; a post it changed gets its fixed time back
        $labels = $this->settleNewPost();
        if ($labels !== []) {
            $this->posts[$case] = $labels;
        }
        if ($action === 'edit') {
            $this->settleStoredPost($id);
        }
        $this->recordLabelled($case, $response);
        if ($next === null) {
            return;
        }
        $location = (string) $response->header('Location');
        $target = $location !== '' && str_starts_with($location, $this->baseUrl()) ? '/' . substr($location, strlen($this->baseUrl())) : '/' . $segment . '/edit/';
        if ($labels !== [] && isset($labels['before'])) {
            // the address the answer named was made before the post was given its fixed time: the page is asked at the address it has now
            $target = str_replace($labels['before'], $labels['after'], $this->baseUrl() . ltrim($target, '/'));
            $target = '/' . substr($target, strlen($this->baseUrl()));
        }
        $this->recordLabelled($next, $this->site()->request('GET', $target, $owner));
    }

    /**
     * Records an answer with the labels of every post the scenario has made in place of its id, uuid, slug, address and files (`{post-id:<case>}`, ...,
     * `{file-1:<case>}`, named after the case that made the post), and checks that none is left.
     */
    private function recordLabelled(string $case, SiteResponse $response): void
    {
        $swaps = [];
        foreach ($this->posts as $maker => $labels) {
            foreach ($labels as $what => $value) {
                if ($value === '') {
                    continue;
                }
                $label = '{' . match ($what) {
                    'before', 'after' => 'post-address',
                    'uuid' => 'post-uuid',
                    'id' => 'post-id',
                    'slug' => 'post-slug',
                    default => $what,
                } . ':' . $maker . '}';
                $swaps[$value] = $label;
                $swaps[str_replace('/', '\\/', $value)] = $label;
                // as a script writes it (`e('js')`): a dash is `\u002D`
                $swaps[str_replace(['-', '/'], ['\\u002D', '\\/'], $value)] = $label;
            }
        }
        // the longer first, so that an address is replaced before the slug or id it holds
        uksort($swaps, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $swap = static fn (string $text): string => strtr($text, $swaps);
        $labelled = new SiteResponse($response->status, array_map($swap, $response->headers), $swap($response->body), array_map($swap, $response->lines));
        foreach ($this->posts as $maker => $labels) {
            $this->assertStringNotContainsString($labels['id'], $labelled->body . implode("\n", $labelled->lines), $case . ': the id of the post of ' . $maker . ' is replaced by its label everywhere');
        }
        $this->assertRecordedAnswer(self::GROUP, $case, $labelled);
    }

    /**
     * The post a request made, if any (the newest of Bob's posts that has no fixed time yet): given a fixed `created` and `updated`, and described for
     * its labels (empty when the request made none).
     *
     * @return array<string, string>
     */
    private function settleNewPost(): array
    {
        $this->made++;
        $found = $this->runInSite(str_replace('%N%', (string) $this->made, <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $bob = \Idno\Entities\User::getByHandle('bob');
        $records = $store->find('entities', \Idno\Storage\Criteria::fromLegacyArray(['owner' => $bob->getUUID()]), 1, 0);
        $record = $records[0] ?? null;
        $fixed = (int) strtotime('2026-04-01 12:00:00 UTC');
        if ($record === null || (int) $record['created'] < (int) strtotime('2026-05-01 00:00:00 UTC')) {
            return [];
        }
        $base = \Idno\Core\Idno::site()->config()->getDisplayURL();
        $slug = (string) ($record['slug'] ?? '');
        $before = $slug === '' ? '' : $base . date('Y', (int) $record['created']) . '/' . $slug;
        $record['created'] = $fixed + 60 * %N%;
        $record['updated'] = $fixed + 60 * %N%;
        $store->save('entities', $record);
        $labels = ['id' => (string) $record['_id'], 'uuid' => (string) ($record['uuid'] ?? '')];
        if ($slug !== '') {
            $labels += ['slug' => $slug, 'before' => $before, 'after' => $base . date('Y', $record['created']) . '/' . $slug];
        }
        // the ids of the files the post holds (a picture, a recording, a thumbnail): random, each given a label in order
        preg_match_all('/(?<![0-9a-f])[0-9a-f]{24}(?:[0-9a-f]{8})?(?![0-9a-f])/', json_encode($record, JSON_UNESCAPED_SLASHES), $ids);
        $n = 0;
        foreach (array_unique($ids[0]) as $fileId) {
            if ($fileId !== $labels['id'] && !str_starts_with($fileId, '0000000000004000')) {
                $labels['file-' . (++$n)] = $fileId;
            }
        }

        return $labels;
        PHP));
        $this->assertIsArray($found);

        return $found;
    }

    /** Puts back the fixed `updated` of one of Bob's seeded posts, which an edit has just stamped with the time. */
    private function settleStoredPost(string $id): void
    {
        $this->runInSite('$store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class); $r = $store->findById("entities", ' . $this->literal($id) . ');'
        . ' if ($r === null) { return false; } $r["updated"] = (int) strtotime("2026-03-21 12:00:00 UTC"); $store->save("entities", $r); return true;');
    }

    /**
     * The headers and body of a form of a content type, as the member fills it for an action.
     *
     * @return array{array<string, string>, string|array<string, string>}
     */
    private function filledForm(string $segment, string $action): array
    {
        $word = match ($action) {
            'create' => 'first',
            'draft' => 'unfinished',
            'edit' => 'changed',
            'missing' => 'misaddressed',
            'signed' => 'scripted',
            default => '',
        };
        $fields = match (true) {
            in_array($action, ['refused', 'too-large', 'bad-file', 'delete'], true) => [],
            $action === 'at-note' => ['body' => '@carol thank you for the note', 'access' => 'PUBLIC'],
            default => match ($segment) {
                'status' => ['body' => 'Bob writes a ' . $word . ' note.', 'access' => 'PUBLIC'],
                'reply' => ['body' => 'Bob replies with a ' . $word . ' answer.', 'inreplyto' => 'https://example.org/post/9', 'access' => 'PUBLIC'],
                'entry' => ['title' => 'Bob writes a ' . $word . ' article', 'body' => '<p>Bob writes at length.</p>', 'access' => 'PUBLIC'],
                'photo' => ['title' => 'Bob takes a ' . $word . ' photo', 'body' => 'A caption.', 'access' => 'PUBLIC'],
                'media' => ['title' => 'Bob records a ' . $word . ' sound', 'body' => 'Bob talks.', 'access' => 'PUBLIC'],
                'like' => ['body' => 'https://example.org/bob-' . $word . '-find', 'title' => 'Bob finds a ' . $word . ' page', 'description' => 'Worth reading.', 'access' => 'PUBLIC'],
                'checkin' => ['placename' => 'The ' . ucfirst($word) . ' Cafe', 'lat' => '51.5033', 'long' => '-0.1195', 'body' => 'Coffee.', 'access' => 'PUBLIC'],
                'event' => ['title' => 'Bob plans a ' . $word . ' party', 'body' => 'A party.', 'location' => 'Bob\'s house', 'starttime' => '2026-06-01 18:00', 'endtime' => '2026-06-01 20:00', 'timezone' => 'UTC', 'access' => 'PUBLIC'],
                'rsvp' => ['rsvp' => 'yes', 'body' => 'Bob will come to a ' . $word . ' party.', 'inreplyto' => 'https://example.org/event/9', 'access' => 'PUBLIC'],
            },
        };
        if ($action === 'draft') {
            $fields['publish_status'] = 'draft';
        }
        if (!in_array($action, ['signed'], true)) {
            $fields = ['__bTk' => $this->tokenOf('owner')] + $fields;
        }
        $files = [];
        if ($segment === 'photo' && in_array($action, ['create', 'draft', 'missing', 'signed'], true)) {
            $files[] = ['photo[]', 'pixel.png', 'image/png', (string) base64_decode(self::PIXEL)];
        } elseif ($segment === 'photo' && $action === 'too-large') {
            $files[] = ['photo[]', 'large.png', 'image/png', (string) base64_decode(self::PIXEL) . str_repeat("\0", 40000)];
        } elseif ($segment === 'photo' && $action === 'bad-file') {
            $files[] = ['photo[]', 'pixel.png', 'image/png', (string) base64_decode(self::PIXEL)];
            $files[] = ['photo[]', 'notes.txt', 'text/plain', 'Not a picture.'];
        } elseif ($segment === 'media' && in_array($action, ['create', 'missing', 'signed'], true)) {
            $files[] = ['media', 'sound.mp3', 'audio/mpeg', 'ID3 a sound of a few bytes'];
        }
        if ($segment === 'photo' || $segment === 'media') {
            return self::multipart($fields, $files);
        }

        return [[], $fields];
    }

    /**
     * A multipart body as the photo and media forms post it, and the header that says so.
     *
     * @param array<string, string>                 $fields
     * @param list<array{string, string, string, string}> $files name, file name, type, bytes
     *
     * @return array{array<string, string>, string}
     */
    private static function multipart(array $fields, array $files): array
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as [$name, $file, $type, $bytes]) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $file . "\"\r\nContent-Type: " . $type . "\r\n\r\n" . $bytes . "\r\n";
        }
        $body .= '--' . self::BOUNDARY . "--\r\n";

        return [['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY], $body];
    }
}
