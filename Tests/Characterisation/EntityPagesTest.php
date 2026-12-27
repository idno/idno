<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * What the pages that act on any post do, over HTTP: the share page sends the member to the form of the kind of post that fits, filled with what was
 * shared; a like and a reply are stored and send the member to the post's comments; the owner takes a file off their post; and a caller who may not
 * change a post changes nothing, with the form token of their session. Who is let into each of these pages is ContentPagesMatrixTest's; a like taken
 * back UnlikeRuleTest's; a post another member may not read ContentFormReadAccessTest's. The viewers are `PermalinkSiteCase`'s: Bob owns the posts,
 * Carol is another member, Dora a member the site lets read and not write. Each test starts a site of its own, because the requests change it.
 */
final class EntityPagesTest extends PermalinkSiteCase
{
    /** Bob's public note, his photo and the photo's file, and his photo for the members, which has the same file (`PermalinkSiteCase`). */
    private const NOTE = '00000000000040008000000000000041';

    private const PHOTO = '00000000000040008000000000000063';

    private const PHOTO_FILE = '00000000000040008000000000000013';

    private const SITE_PHOTO = '0000000000004000800000000000006a';

    /** An id no post or file has. */
    private const MISSING = '0000000000004000800000000000fff2';

    /** The pages of another site, a post and an event, as that site serves them (a stand-in). */
    private const REMOTE = 'http://93.184.216.34/entity-pages-reply-page';

    private const REMOTE_EVENT = 'http://93.184.216.34/entity-pages-event-page';

    /**
     * Adds to the site's environment the address that stands in for the other site whose pages the tests fetch.
     */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /**
     * One request by a viewer, with the session's form token in the body when asked.
     *
     * @param array<string, string> $headers Request headers to send besides the viewer's own.
     * @param array<string, string> $fields Form fields to send in the body; none are sent with a GET.
     */
    private function ask(string $method, string $path, string $viewer, array $headers = [], array $fields = [], bool $withToken = false): SiteResponse
    {
        if ($withToken) {
            $fields = ['__bTk' => $this->tokenOf($viewer)] + $fields;
        }

        return $this->site()->request($method, $path, $this->asViewer($viewer, $headers), $method === 'GET' ? null : $fields);
    }

    /** @return array<string, list<array<string, mixed>>> the annotations of a post, by kind */
    /**
     * The annotations stored on a post, read from the record store.
     *
     * @return array<string, list<array<string, mixed>>> The annotations by kind (such as like and reply).
     */
    private function annotationsOf(string $id): array
    {
        $annotations = $this->runInSite('$r = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . ');'
        . ' return array_map(static fn ($list): array => array_values((array) $list), (array) ($r[\'annotations\'] ?? []));');
        $this->assertIsArray($annotations);

        return $annotations;
    }

    /** Catches: a share that drops what was shared, sends the member to the wrong kind of post, or fetches another site's page outside the stand-in. */
    public function testTheShareFormIsFilledFromWhatIsShared(): void
    {
        $this->seedPermalinkContent();
        $this->site()->request('PUT', '/_test/remote/entity-pages-reply-page', [], '<!doctype html><html><head><title>A post elsewhere</title></head><body>'
        . '<div class="h-entry"><a class="p-author h-card" href="https://example.org/erin">Erin</a><p class="e-content p-name">Erin writes a post worth answering.</p></div></body></html>');
        $this->site()->request('PUT', '/_test/remote/entity-pages-event-page', [], '<!doctype html><html><head><title>An event elsewhere</title></head><body>'
        . '<div class="h-event"><a class="p-name u-url" href="http://93.184.216.34/entity-pages-event-page">Meetup</a></div></body></html>');
        $shares = [
            'no address' => ['/share/', 'status/edit?body=+&hidenav=&sharing=1&share_type=note', 'name="body"'],
            'a page' => ['/share/?share_url=' . rawurlencode('https://example.org/shared-page') . '&share_title=' . rawurlencode('A page worth sharing'),
                'status/edit?body=A+page+worth+sharing+https%3A%2F%2Fexample.org%2Fshared-page&share_url=https%3A%2F%2Fexample.org%2Fshared-page&hidenav=&sharing=1&share_type=note', 'A page worth sharing https://example.org/shared-page'],
            'a post elsewhere' => ['/share/?share_url=' . rawurlencode(self::REMOTE),
                'status/edit?url=http%3A%2F%2F93.184.216.34%2Fentity-pages-reply-page&share_url=http%3A%2F%2F93.184.216.34%2Fentity-pages-reply-page&hidenav=&sharing=1&share_type=reply', 'value="' . self::REMOTE . '"'],
            'an event elsewhere' => ['/share/?share_url=' . rawurlencode(self::REMOTE_EVENT),
                'rsvp/edit?url=http%3A%2F%2F93.184.216.34%2Fentity-pages-event-page&share_url=http%3A%2F%2F93.184.216.34%2Fentity-pages-event-page&hidenav=&sharing=1&share_type=rsvp', 'value="' . self::REMOTE_EVENT . '"'],
            'a bookmark asked for' => ['/share/?share_type=bookmark&share_url=' . rawurlencode('https://example.org/a-bookmark'),
                'like/edit?url=https%3A%2F%2Fexample.org%2Fa-bookmark&share_url=https%3A%2F%2Fexample.org%2Fa-bookmark&hidenav=&sharing=1&share_type=bookmark', 'value="https://example.org/a-bookmark"'],
        ];
        foreach ($shares as $what => [$share, $address, $holds]) {
            $answer = $this->ask('GET', $share, 'owner');
            $this->assertSame(302, $answer->status, $what);
            $this->assertSame($this->baseUrl() . $address, $answer->header('Location'), $what);
            $form = $this->ask('GET', '/' . $address, 'owner');
            $this->assertSame(200, $form->status, $what . ': the form it sends the member to');
            $this->assertStringContainsString($holds, $form->body, $what . ': the form holds what was shared');
        }
    }

    /** Catches: a like or a reply that is not stored as the member's, sends them off the post, or is stored on a post that is not there. */
    public function testALikeAndAReplyAreStoredAndSendTheMemberToTheComments(): void
    {
        $paths = $this->seedPermalinkContent();
        $comments = $this->baseUrl() . ltrim((string) $paths['bob-public'], '/') . '#comments';
        $carol = (string) $paths['ids']['carol'];

        $like = $this->ask('POST', '/annotation/post/', 'member', [], ['object' => self::NOTE, 'type' => 'like'], true);
        $this->assertSame([302, $comments], [$like->status, $like->header('Location')], 'a like');
        $reply = $this->ask('POST', '/annotation/post/', 'member', [], ['object' => self::NOTE, 'type' => 'reply', 'body' => 'Carol answers Bob\'s note.'], true);
        $this->assertSame([302, $comments], [$reply->status, $reply->header('Location')], 'a reply');

        $stored = $this->annotationsOf(self::NOTE);
        $this->assertSame([$carol], array_column($stored['like'] ?? [], 'owner_id'), 'the like is Carol\'s');
        $this->assertSame([true], array_column($stored['like'] ?? [], 'made_here'), 'and made on this site');
        $this->assertSame(['Carol answers Bob\'s note.'], array_column($stored['reply'] ?? [], 'content'), 'the reply is stored with its words');
        $this->assertSame([$carol], array_column($stored['reply'] ?? [], 'owner_id'), 'the reply is Carol\'s');
        $this->assertStringContainsString('Carol answers Bob&#039;s note.', $this->ask('GET', '/' . $paths['bob-public'], 'visitor')->body, 'the post shows the reply');

        $before = $this->entitiesFingerprint();
        $missing = $this->ask('POST', '/annotation/post/', 'member', [], ['object' => 'https://fixture.example/view/' . self::MISSING, 'type' => 'reply', 'body' => 'Hello?'], true);
        $this->assertSame(410, $missing->status, 'a post that is not there');
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing is stored for a post that is not there');
    }

    /** Catches: a file the owner removes that stays on the post, or a removal that leaves the owner somewhere other than the post. */
    public function testTheOwnerTakesAFileOffTheirPost(): void
    {
        $paths = $this->seedPermalinkContent();
        $photo = $this->baseUrl() . ltrim((string) $paths['bob-photo'], '/');
        $files = fn (): array => (array) $this->runInSite('return array_column(\Idno\Common\Entity::getByID(' . $this->literal(self::PHOTO) . ')->getAttachments(), \'_id\');');
        $this->assertSame([self::PHOTO_FILE], $files());

        $missing = $this->ask('POST', '/attachment/' . self::MISSING . '/' . self::PHOTO_FILE . '/', 'owner', ['Referer' => $photo], [], true);
        $this->assertSame(410, $missing->status, 'a post that is not there');
        $answer = $this->ask('POST', '/attachment/' . self::PHOTO . '/' . self::PHOTO_FILE . '/', 'owner', ['Referer' => $photo], [], true);
        $this->assertSame([302, $photo], [$answer->status, $answer->header('Location')], 'the owner is sent back to the post');
        $this->assertSame([], $files(), 'the file is off the post');
    }

    /**
     * A member the site lets read only, another member and a visitor's session send the form token of their own session to each address that changes a
     * post: each is refused, and no post is created, changed or deleted.
     */
    public function testACallerWhoMayNotChangeAPostChangesNothingWithTheirFormToken(): void
    {
        $paths = $this->seedPermalinkContent();
        $this->seedReadOnlyMember();
        $photo = $this->baseUrl() . ltrim((string) $paths['bob-photo'], '/');
        $home = ['Referer' => $this->baseUrl()];
        $cases = [
            'a read-only member\'s edit of any post' => ['/edit/' . self::NOTE, 'readonly', [], ['body' => 'Dora rewrites Bob\'s note.'], 404],
            'another member\'s edit of any post' => ['/edit/' . self::NOTE, 'member', [], ['body' => 'Carol rewrites Bob\'s note.'], 404],
            'a read-only member\'s share' => ['/share/', 'readonly', [], ['share_url' => 'https://example.org/shared-page'], 404],
            'a read-only member\'s delete' => ['/delete/' . self::NOTE, 'readonly', $home, [], 403],
            'another member\'s delete' => ['/delete/' . self::NOTE, 'member', $home, [], 403],
            'a visitor\'s delete' => ['/delete/' . self::NOTE, 'anonymous', $home, [], 403],
            'another member\'s removal of a file' => ['/attachment/' . self::PHOTO . '/' . self::PHOTO_FILE . '/', 'member', ['Referer' => $photo], [], 403],
            'a read-only member\'s removal of a file' => ['/attachment/' . self::SITE_PHOTO . '/' . self::PHOTO_FILE . '/', 'readonly', ['Referer' => $photo], [], 403],
            'a visitor\'s removal of a file' => ['/attachment/' . self::SITE_PHOTO . '/' . self::PHOTO_FILE . '/', 'anonymous', ['Referer' => $photo], [], 403],
            'a read-only member\'s reply' => ['/annotation/post/', 'readonly', [], ['object' => self::NOTE, 'type' => 'reply', 'body' => 'Dora answers.'], 403],
            'a visitor\'s like' => ['/annotation/post/', 'anonymous', [], ['object' => self::NOTE, 'type' => 'like'], 403],
        ];
        $before = $this->entitiesFingerprint();
        foreach ($cases as $what => [$path, $viewer, $headers, $fields, $status]) {
            $this->assertSame($status, $this->ask('POST', $path, $viewer, $headers, $fields, true)->status, $what);
        }
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing is created, changed or deleted');
    }
}
