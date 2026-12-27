<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * What each content type's form stores when it is posted, and where it sends the member: for the status update, the reply, the article, the photo, the
 * audio or video post, the bookmark, the check-in, the event and the RSVP, a new post published and saved as a draft, an edit of Bob's post by Bob and by
 * an administrator, and a new post made by a signed request; that a member the site lets read only, a visitor's session and another member change
 * nothing with the form token of their own session; a draft saved again and published; `forward-to`, a script's and a JSON request; a photo given
 * several pictures; and what a form is filled with from the query or from the page a bookmark names, printed as text.
 *
 * Held elsewhere: who is let into each form, and a POST with no form token, ContentPagesMatrixTest; a form that cannot be saved RefusedFormKeepsChoicesTest;
 * a picture too large or one of several refused PhotoUploadErrorTest; an edit address that names no post or a post of another type ContentPagesTest (unit);
 * deletes PostDeletePagesAccessTest; `forward-to` off the site PermalinkWriteAccessTest. The site is the permalink's (`PermalinkSiteCase`: Bob owns a
 * post of each type). Each test starts a site of its own, because the requests change it.
 */
final class ContentFormWritesTest extends PermalinkSiteCase
{
    /**
     * Each segment: the class of its posts, and the fixed id of Bob's post of that type (`PermalinkSiteCase`).
     */
    private const TYPES = [
        'status' => [\IdnoPlugins\Status\Status::class, '00000000000040008000000000000041'],
        'reply' => [\IdnoPlugins\Status\Status::class, '00000000000040008000000000000061'],
        'entry' => [\IdnoPlugins\Text\Entry::class, '00000000000040008000000000000062'],
        'photo' => [\IdnoPlugins\Photo\Photo::class, '00000000000040008000000000000063'],
        'media' => [\IdnoPlugins\Media\Media::class, '00000000000040008000000000000064'],
        'like' => [\IdnoPlugins\Like\Like::class, '00000000000040008000000000000065'],
        'checkin' => [\IdnoPlugins\Checkin\Checkin::class, '00000000000040008000000000000066'],
        'event' => [\IdnoPlugins\Event\Event::class, '00000000000040008000000000000067'],
        'rsvp' => [\IdnoPlugins\Event\RSVP::class, '00000000000040008000000000000068'],
    ];

    /** The segments whose form saves a draft. */
    private const DRAFTS = ['status', 'reply', 'entry', 'photo', 'like', 'checkin', 'event'];

    /** A value a person can type that would be markup if a form printed it as it came. */
    private const HOSTILE = '"><x-canary a=\'1';

    /** The boundary of the multipart bodies the photo and media forms send. */
    private const BOUNDARY = '----idno-content-form-boundary';

    /** A picture of one pixel (PNG). */
    private const PIXEL = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

    /** The page the bookmark form is filled from, as another site serves it. */
    private const REMOTE = 'http://93.184.216.34/content-writes-bookmark';

    /** @var array<string, string> the form token of each viewer's session in this test */
    private array $tokens = [];

    /** Starts the site with an outbound request stand-in, so a form that fetches an address does not reach the network. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /** Catches: a form that stores a post of the wrong type, as someone else's, without what was typed, or publishes a draft; an edit that is not saved, or that gives an administrator the member's post. */
    public function testEachFormMakesAndEditsAPostOfItsType(): void
    {
        $this->seedPermalinkContent();
        $bob = $this->userId('bob');
        foreach (self::TYPES as $segment => [$class, $id]) {
            [$headers, $body] = $this->filledForm($segment, 'first', 'owner');
            $answer = $this->site()->request('POST', '/' . $segment . '/edit/', $this->asViewer('owner', $headers), $body);
            $made = $this->madePost($bob, self::words($segment, 'first'));
            $this->assertNotNull($made, $segment . ': a post is made, holding what was typed');
            $this->assertSame($class, $made['entity_subtype'], $segment . ': of the form\'s type');
            $this->assertSame('PUBLIC', $made['access'], $segment);
            $this->assertSame('published', $made['publish_status'] ?? 'published', $segment);
            $this->assertSame(302, $answer->status, $segment);
            $this->assertSame($made['url'], $answer->header('Location'), $segment . ': the member is sent to the new post');

            [$headers, $body] = $this->filledForm($segment, 'changed', 'owner');
            $answer = $this->site()->request('POST', '/' . $segment . '/edit/' . $id, $this->asViewer('owner', $headers), $body);
            $edited = $this->stored($id);
            $this->assertStringContainsString(self::words($segment, 'changed'), (string) json_encode($edited, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $segment . ': the owner\'s edit is saved');
            $this->assertSame(302, $answer->status, $segment . ': the owner\'s edit');
            $this->assertSame($edited['url'], $answer->header('Location'), $segment . ': the owner is sent to the post');

            [$headers, $body] = $this->filledForm($segment, 'administered', 'admin');
            $answer = $this->site()->request('POST', '/' . $segment . '/edit/' . $id, $this->asViewer('admin', $headers), $body);
            $edited = $this->stored($id);
            $this->assertSame(302, $answer->status, $segment . ': an administrator\'s edit');
            $this->assertStringContainsString(self::words($segment, 'administered'), (string) json_encode($edited, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $segment . ': an administrator\'s edit is saved');
            $this->assertSame($bob, $edited['owner'], $segment . ': the post an administrator edits stays its member\'s');
        }

        foreach (self::DRAFTS as $segment) {
            [$headers, $body] = $this->filledForm($segment, 'unfinished', 'owner', ['publish_status' => 'draft']);
            $answer = $this->site()->request('POST', '/' . $segment . '/edit/', $this->asViewer('owner', $headers), $body);
            $made = $this->madePost($bob, self::words($segment, 'unfinished'));
            $this->assertNotNull($made, $segment . ': the draft is stored');
            $this->assertSame('draft', $made['publish_status'] ?? null, $segment . ': as a draft');
            $this->assertSame([302, $this->baseUrl() . 'drafts/'], [$answer->status, $answer->header('Location')], $segment . ': the member is sent to the drafts');
        }

        // an article's markup is stored as it was typed; a note that names a member links to them
        $this->assertSame('<p>Bob writes at length.</p>', $this->stored(self::TYPES['entry'][1])['body']);
        $answer = $this->site()->request('POST', '/status/edit/', $this->asViewer('owner'), ['__bTk' => $this->token('owner'), 'body' => '@carol thank you for the note', 'access' => 'PUBLIC']);
        $this->assertNotNull($this->madePost($bob, '"body":"@carol thank you for the note"'), 'the note is stored as it was typed');
        $page = $this->site()->request('GET', '/' . substr((string) $answer->header('Location'), strlen($this->baseUrl())));
        $this->assertStringContainsString('href="' . $this->baseUrl() . 'profile/carol"', $page->body, 'the name is a link to the member');
    }

    /** Catches: a signed request (an app's) that stores nothing, stores the post as nobody, or is sent a page instead of the post's address as data. */
    public function testASignedRequestMakesAPostAndIsToldWhereItIsAsData(): void
    {
        $this->seedPermalinkContent();
        $bob = $this->userId('bob');
        $key = $this->bobsKey();
        foreach (self::TYPES as $segment => [$class]) {
            $address = '/' . $segment . '/edit/';
            [$headers, $body] = $this->filledForm($segment, 'scripted', null);
            $answer = $this->site()->request('POST', $address, $headers + self::signedHeadersFor('bob', $key, $address), $body);
            $made = $this->madePost($bob, self::words($segment, 'scripted'));
            $this->assertNotNull($made, $segment . ': a post is made, holding what was sent');
            $this->assertSame($class, $made['entity_subtype'], $segment);
            $this->assertSame(200, $answer->status, $segment);
            $this->assertSame('application/json', $answer->header('Content-Type'), $segment);
            $this->assertSame(['location' => $made['url'] . '?_t=json'], $answer->json(), $segment);
        }
    }

    /**
     * Catches: a member the site lets read only, or a visitor holding a form token of their own session, making a post through a form; another member
     * changing Bob's.
     */
    public function testACallerWhoMayNotWriteMakesAndChangesNothingWithTheirFormToken(): void
    {
        $this->seedPermalinkContent();
        $this->seedReadOnlyMember();
        $before = $this->entitiesFingerprint();
        foreach (self::TYPES as $segment => [, $id]) {
            foreach (['readonly' => '/' . $segment . '/edit/', 'anonymous' => '/' . $segment . '/edit/', 'member' => '/' . $segment . '/edit/' . $id] as $viewer => $address) {
                [$headers, $body] = $this->filledForm($segment, 'forbidden', $viewer);
                $answer = $this->site()->request('POST', $address, $this->asViewer($viewer, $headers), $body);
                $this->assertSame(403, $answer->status, $segment . ' by ' . $viewer);
            }
        }
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing is created, changed or deleted');
    }

    /**
     * Catches: a draft published when it is saved again, or not published when the member says so; `forward-to` on the site ignored; a script's or a
     * JSON request sent a page to draw instead of an answer it can read.
     */
    public function testADraftIsPublishedWhenTheMemberSaysAndAFormSendsTheMemberWhereTheyAsked(): void
    {
        $this->seedPermalinkContent();
        $bob = $this->userId('bob');
        [, $body] = $this->filledForm('status', 'unfinished', 'owner', ['publish_status' => 'draft']);
        $this->site()->request('POST', '/status/edit/', $this->asViewer('owner'), $body);
        $draft = (string) $this->madePost($bob, 'Bob writes a unfinished note.')['_id'];

        [, $body] = $this->filledForm('status', 'resaved', 'owner', ['publish_status' => 'draft']);
        $answer = $this->site()->request('POST', '/status/edit/' . $draft, $this->asViewer('owner'), $body);
        $this->assertSame([302, $this->baseUrl() . 'drafts/'], [$answer->status, $answer->header('Location')], 'a draft saved again');
        $this->assertSame(['draft', 'Bob writes a resaved note.'], [$this->stored($draft)['publish_status'], $this->stored($draft)['body']], 'is saved, and is still a draft');

        [, $body] = $this->filledForm('status', 'finished', 'owner', ['publish_status' => 'published']);
        $answer = $this->site()->request('POST', '/status/edit/' . $draft, $this->asViewer('owner'), $body);
        $published = $this->stored($draft);
        $this->assertSame('published', $published['publish_status'], 'a draft the member publishes');
        $this->assertSame([302, $published['url']], [$answer->status, $answer->header('Location')], 'sends them to the post');

        [, $body] = $this->filledForm('status', 'forwarded', 'owner', ['forward-to' => $this->baseUrl() . 'content/all/']);
        $answer = $this->site()->request('POST', '/status/edit/', $this->asViewer('owner'), $body);
        $this->assertSame([302, $this->baseUrl() . 'content/all/'], [$answer->status, $answer->header('Location')], 'forward-to on the site');
        $this->assertNotNull($this->madePost($bob, 'Bob writes a forwarded note.'));

        [, $body] = $this->filledForm('status', 'requested', 'owner');
        $answer = $this->site()->request('POST', '/status/edit/', $this->asViewer('owner', ['X-Requested-With' => 'XMLHttpRequest']), $body);
        $this->assertNotNull($this->madePost($bob, 'Bob writes a requested note.'), 'a script\'s post is stored');
        $this->assertSame(200, $answer->status, 'a script is answered where it is');
        $this->assertNull($answer->header('Location'), 'a script is not redirected');
        $this->assertSame('application/json', $answer->header('Content-Type'));

        [, $body] = $this->filledForm('status', 'listed', 'owner');
        $answer = $this->site()->request('POST', '/status/edit/?_t=json', $this->asViewer('owner'), $body);
        $made = $this->madePost($bob, 'Bob writes a listed note.');
        $this->assertNotNull($made, 'a JSON request\'s post is stored');
        $this->assertSame([302, $made['url'] . '?_t=json'], [$answer->status, $answer->header('Location')], 'a JSON request is sent to the post as data');
    }

    /** Catches: a photo post that keeps one of the pictures it is given, or an edit that adds a picture and drops the one the post had. */
    public function testAPhotoPostKeepsEveryPictureItIsGiven(): void
    {
        $this->seedPermalinkContent();
        $bob = $this->userId('bob');
        $pixel = (string) base64_decode(self::PIXEL);
        [$headers, $body] = self::multipart(['__bTk' => $this->token('owner'), 'title' => 'Bob takes two photos', 'access' => 'PUBLIC'], [['photo[]', 'one.png', 'image/png', $pixel], ['photo[]', 'two.png', 'image/png', $pixel]]);
        $answer = $this->site()->request('POST', '/photo/edit/', $this->asViewer('owner', $headers), $body);
        $made = $this->madePost($bob, 'Bob takes two photos');
        $this->assertSame(302, $answer->status);
        $this->assertNotNull($made);
        $this->assertCount(2, $made['attachments'], 'a post given two pictures holds both');

        $photo = self::TYPES['photo'][1];
        [$headers, $body] = self::multipart(['__bTk' => $this->token('owner'), 'title' => 'Bob retouches his photo', 'access' => 'PUBLIC'], [['photo[]', 'another.png', 'image/png', $pixel]]);
        $answer = $this->site()->request('POST', '/photo/edit/' . $photo, $this->asViewer('owner', $headers), $body);
        $this->assertSame(302, $answer->status);
        $this->assertCount(2, $this->stored($photo)['attachments'], 'a picture added to a photo post is kept beside the one it had');
    }

    /** Catches: what the query fills a form with printed as markup, or the bookmark form not filled with the title of the page it names. */
    public function testAFormIsFilledFromTheQueryAndTheBookmarkedPageAsText(): void
    {
        $this->seedPermalinkContent();
        $query = '?url=' . rawurlencode('https://example.org/answered' . self::HOSTILE) . '&body=' . rawurlencode('Bob starts' . self::HOSTILE) . '&tags=' . rawurlencode('#bob' . self::HOSTILE);
        $status = $this->site()->request('GET', '/status/edit/' . $query, $this->asViewer('owner'));
        $rsvp = $this->site()->request('GET', '/rsvp/edit/?url=' . rawurlencode('https://example.org/event/5' . self::HOSTILE), $this->asViewer('owner'));
        foreach (['status' => [$status, ['https://example.org/answered&quot;', 'Bob starts&quot;']], 'rsvp' => [$rsvp, ['https://example.org/event/5&quot;']]] as $form => [$answer, $shown]) {
            $this->assertSame(200, $answer->status, $form);
            $this->assertStringNotContainsString('<x-canary', $answer->body, $form . ': what the query fills in is printed as text');
            foreach ($shown as $value) {
                $this->assertStringContainsString($value, $answer->body, $form . ': what the query fills in is in the form');
            }
        }

        $this->site()->request('PUT', '/_test/remote/content-writes-bookmark', [], "<!doctype html><html><head><title>Bob's remote find</title></head><body><p>A page worth keeping.</p></body></html>");
        $answer = $this->site()->request('GET', '/like/edit/?url=' . rawurlencode(self::REMOTE), $this->asViewer('owner'));
        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('value="' . self::REMOTE . '"', $answer->body, 'the address is in the form');
        $this->assertStringContainsString('value="Bob&#039;s remote find"', $answer->body, 'the title of the page it names is in the form');
    }

    /** The form token of a viewer's session, asked once a test. */
    private function token(string $viewer): string
    {
        return $this->tokens[$viewer] ??= $this->tokenOf($viewer);
    }

    /** The id of a member, as a post's `owner` holds it. */
    private function userId(string $handle): string
    {
        return (string) $this->runInSite('return (string) \Idno\Entities\User::getByHandle(' . $this->literal($handle) . ')->getID();');
    }

    /**
     * The stored record of a post, with its address (`url`).
     *
     * @return array<string, mixed> The post's stored record, plus its address under `url`.
     */
    private function stored(string $id): array
    {
        $record = $this->runInSite('$r = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById("entities", ' . $this->literal($id) . ');'
        . ' if ($r === null) { return null; } $e = \Idno\Common\Entity::getByID(' . $this->literal($id) . '); return $r + ["url" => $e ? $e->getURL() : null];');
        $this->assertIsArray($record, $id . ' is stored');

        return $record;
    }

    /**
     * The post of a member that a request of this test made (the seeded posts are all older) and that holds the words, with its address; null when there
     * is none.
     *
     * @return array<string, mixed>|null The stored record of the post (see `stored()`), or null when no such post was made.
     */
    private function madePost(string $owner, string $words): ?array
    {
        $id = $this->runInSite('foreach (\Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->find("entities", \Idno\Storage\Criteria::fromLegacyArray(["owner" => ' . $this->literal($owner) . ']), 1000, 0) as $r) {'
        . ' if ((int) $r["created"] >= (int) strtotime("2026-05-01 00:00:00 UTC") && str_contains(json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ' . $this->literal($words) . ')) { return (string) $r["_id"]; } } return null;');

        return is_string($id) ? $this->stored($id) : null;
    }

    /** The words a form of a segment is filled with, for one request: what the stored post must hold. */
    private static function words(string $segment, string $word): string
    {
        return match ($segment) {
            'status' => 'Bob writes a ' . $word . ' note.',
            'reply' => 'Bob replies with a ' . $word . ' answer.',
            'entry' => 'Bob writes a ' . $word . ' article',
            'photo' => 'Bob takes a ' . $word . ' photo',
            'media' => 'Bob records a ' . $word . ' sound',
            'like' => 'Bob finds a ' . $word . ' page',
            'checkin' => 'The ' . ucfirst($word) . ' Cafe',
            'event' => 'Bob plans a ' . $word . ' party',
            'rsvp' => 'Bob will come to a ' . $word . ' party.',
        };
    }

    /**
     * The headers and body of a segment's form, filled for one request, with the form token of the viewer's session (none for a signed request).
     *
     * @param array<string, string> $more Fields that replace or add to the form's own fields, by name.
     *
     * @return array{array<string, string>, string|array<string, string>} The request headers, then the body to post.
     */
    private function filledForm(string $segment, string $word, ?string $viewer, array $more = []): array
    {
        $words = self::words($segment, $word);
        $fields = match ($segment) {
            'status' => ['body' => $words],
            'reply' => ['body' => $words, 'inreplyto' => 'https://example.org/post/9'],
            'entry' => ['title' => $words, 'body' => '<p>Bob writes at length.</p>'],
            'photo' => ['title' => $words, 'body' => 'A caption.'],
            'media' => ['title' => $words, 'body' => 'Bob talks.'],
            'like' => ['body' => 'https://example.org/bob-' . $word . '-find', 'title' => $words, 'description' => 'Worth reading.'],
            'checkin' => ['placename' => $words, 'lat' => '51.5033', 'long' => '-0.1195', 'body' => 'Coffee.'],
            'event' => ['title' => $words, 'body' => 'A party.', 'location' => 'Bob\'s house', 'starttime' => '2026-06-01 18:00', 'endtime' => '2026-06-01 20:00', 'timezone' => 'UTC'],
            'rsvp' => ['rsvp' => 'yes', 'body' => $words, 'inreplyto' => 'https://example.org/event/9'],
        } + ['access' => 'PUBLIC'] + $more;
        if ($viewer !== null) {
            $fields = ['__bTk' => $this->token($viewer)] + $fields;
        }
        $files = match ($segment) {
            'photo' => [['photo[]', 'pixel.png', 'image/png', (string) base64_decode(self::PIXEL)]],
            'media' => [['media', 'sound.mp3', 'audio/mpeg', 'ID3 a sound of a few bytes']],
            default => null,
        };
        if ($files === null) {
            return [[], $fields];
        }
        // an edit keeps the post's file: the form sends none
        return self::multipart($fields, $word === 'changed' || $word === 'administered' ? [] : $files);
    }

    /**
     * A multipart body as the photo and media forms post it, and the header that says so.
     *
     * @param array<string, string>                       $fields The text fields of the form, by name.
     * @param list<array{string, string, string, string}> $files  name, file name, type, bytes
     *
     * @return array{array<string, string>, string} The request headers (with the boundary), then the multipart body.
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
