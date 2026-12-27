<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A webmention sent to the endpoint (`/webmention/`) over HTTP: which addresses of the site take one, what a post holds afterwards, which source and
 * which target are refused (without the source being fetched when the target names nothing a visitor may see), who the mention is received as, and
 * that the endpoint stays open on a private site.
 *
 * The sources are real: the site fetches each from `http://93.184.216.34/<name>`, a public address that passes the first check and that the test
 * environment answers from the site's own `/_test/remote/<name>` (`Tests\Fixtures\RemoteDocumentController`, `LocalOnlyHttpClient`'s stand-in), so
 * a mention goes through the endpoint, the fetch and the page it is aimed at. An accepted mention changes the site, so each test has a site of its own.
 *
 * What the endpoint decides alone (an incomplete or malformed request, a self-mention, a source that cannot be had) is held by
 * `Tests\Unit\Http\Webmention\WebmentionEndpointTest`; which addresses are targets, by `Tests\Kernel\WebmentionTargetsTest`.
 */
final class ReceivedWebmentionTest extends PermalinkSiteCase
{
    /** The address the sources are fetched from. */
    private const SOURCES = 'http://93.184.216.34/';

    private const KINDS = ['reply' => 'u-in-reply-to', 'like' => 'u-like-of', 'share' => 'u-repost-of', 'mention' => ''];

    /** Bob's public note, which the accepted mentions are aimed at. */
    private const POST = '00000000000040008000000000000041';

    /** Bob's note only he may read. */
    private const PRIVATE_POST = '00000000000040008000000000000043';

    /** The site is seeded without Bob's post of each content type and the notes that go with them, so the site is seeded faster. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /** The environment the site starts with: the shared one, and the sources' fixed address stands in for a remote host that may be fetched. */
    protected function siteEnvironment(): array
    {
        return parent::siteEnvironment() + ['IDNO_TEST_REMOTE_STAND_IN' => '93.184.216.34:80'];
    }

    /** Stores a source page: it links to `$target` as `$kind` says, and declares itself at its own address. Returns the source's address. */
    private function source(string $name, string $target, string $kind = 'reply', int $status = 200, bool $linksToTarget = true): string
    {
        $address = self::SOURCES . $name;
        $class = self::KINDS[$kind];
        $link = !$linksToTarget ? '<p>No link here.</p>' : ($class === '' ? '<a href="' . $target . '">a post</a>' : '<a class="' . $class . '" href="' . $target . '">a post</a>');
        $html = '<!doctype html><html><head><title>A page on another site</title></head><body><div class="h-entry"><a class="u-url" href="' . $address . '">permalink</a>'
            . '<div class="p-author h-card"><a class="p-name u-url" href="https://remote.example/">Remote Author</a></div>' . $link
            . '<div class="e-content p-name">The text of ' . $name . '</div></div></body></html>';
        $stored = $this->site()->request('PUT', '_test/remote/' . $name . '?status=' . $status, ['Content-Type' => 'text/html'], $html);
        $this->assertSame(204, $stored->status);

        return $address;
    }

    /** @return list<string> the sources the site has fetched since this was last asked */
    private function fetched(): array
    {
        $answer = $this->site()->request('GET', '_test/remote-fetched');
        $this->assertSame(200, $answer->status);

        return $answer->json();
    }

    /**
     * Sends a mention and asserts the answer: a 202 with no body when `$error` is null, else a 400 whose JSON names the error.
     */
    private function mention(string $why, string $source, string $target, ?string $error, string $viewer = 'visitor'): void
    {
        $answer = $this->site()->request('POST', 'webmention/', $this->asViewer($viewer), ['source' => $source, 'target' => $target]);
        if ($error === null) {
            $this->assertSame(202, $answer->status, $why . ' ' . $answer->body);
            $this->assertSame('', $answer->body, $why);

            return;
        }
        $this->assertSame(400, $answer->status, $why);
        $this->assertStringContainsString('application/json', (string) $answer->header('Content-Type'), $why);
        $this->assertSame($error, json_decode($answer->body, true)['error'] ?? null, $why);
    }

    /**
     * The annotations stored on a post's record, by kind and then by key, read from the record store.
     *
     * @param string $id The record id of the post.
     * @return array<string, array<string, array<string, mixed>>> The post's annotations as the record holds them.
     */
    private function stored(string $id): array
    {
        $stored = $this->runInSite('return \\Idno\\Core\\Idno::container()->get(\\Idno\\Storage\\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . ')[\'annotations\'] ?? [];');
        $this->assertIsArray($stored);

        return $stored;
    }

    /**
     * The names of the sources of a post's stored annotations, by kind (the part of each annotation's address after the sources' base address).
     *
     * @param string $id The record id of the post.
     * @return array<string, list<string>> The sources of the post's annotations (their names), by kind.
     */
    private function storedSources(string $id): array
    {
        return array_map(
            static fn (array $list): array => array_map(static fn (array $annotation): string => substr((string) $annotation['permalink'], strlen(self::SOURCES)), array_values($list)),
            $this->stored($id)
        );
    }

    /**
     * The full address on the test site of a path relative to the site root.
     *
     * @param string $path The path, with or without a leading slash.
     * @return string The absolute address.
     */
    private function address(string $path): string
    {
        return rtrim($this->baseUrl(), '/') . '/' . ltrim($path, '/');
    }

    /** Gives Bob's public note the short address `bobpub`, stored on its record. */
    private function giveThePostAShortlink(): void
    {
        $this->runInSite('$store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class); $record = $store->findById(\'entities\', ' . $this->literal(self::POST) . '); $record[\'shorturl\'] = \'bobpub\'; $store->save(\'entities\', $record); return true;');
    }

    /**
     * Each way a sender may write the address of a post, a profile or a stream is taken, and a mention of a post stores an annotation on it; an address of
     * another host or port, or of something that takes no mention or that a visitor may not see, is refused, stores nothing, and its source is never fetched.
     */
    public function testEachAddressOfAPageThatTakesMentionsIsTakenAndEveryOtherIsRefusedUnfetched(): void
    {
        $paths = $this->seedPermalinkContent();
        $this->giveThePostAShortlink();
        $post = $this->address($paths['bob-public']);
        $port = (int) parse_url($this->baseUrl(), PHP_URL_PORT);
        $taken = [
            'mention-post-public' => $post,
            'mention-post-markdown-address' => $post . '.md',
            'mention-post-fragment' => $post . '#reply-1',
            'mention-post-query' => $post . '?_t=json',
            'mention-post-trailing-slash' => $post . '/',
            'mention-post-other-scheme' => 'https' . substr($post, 4),
            'mention-post-cafe' => $this->address($paths['cafe']),
            'mention-post-cafe-lower-hex' => (string) preg_replace_callback('/%[0-9A-F]{2}/', static fn (array $m): string => strtolower($m[0]), $this->address($paths['cafe'])),
            'mention-view-address' => $this->address('view/' . self::POST),
            'mention-view-note-address' => $this->address($paths['view-note']),
            'mention-entry-address' => $this->address('entry/00000000000040008000000000000046/caf-notes'),
            'mention-shortlink' => $this->address('s/bobpub'),
            'mention-profile' => $this->address('profile/bob'),
            'mention-profile-types' => $this->address('profile/bob/note'),
            'mention-content-address' => $this->address('content/all'),
            'mention-home-index-php' => $this->address('index.php'),
            'mention-home-single-user' => $this->address(''),
        ];
        $refused = [
            'mention-post-other-host-name' => str_replace('127.0.0.1', 'localhost', $post),
            'mention-post-www-alias' => str_replace('://', '://www.', $post),
            'mention-post-other-port' => str_replace(':' . $port . '/', ':' . ($port + 1) . '/', $post),
            'mention-post-no-host' => '/' . ltrim($paths['bob-public'], '/'),
            'mention-private-post' => $this->address($paths['bob-owner']),
            'mention-members-only-post' => $this->address($paths['bob-site']),
            'mention-draft-post' => $this->address($paths['bob-draft']),
            'mention-deleted-post' => $this->address($paths['deleted']),
            'mention-missing-post' => $this->address('2026/no-such-slug-here'),
            'mention-nothing-serves' => $this->address('2000/does-not-exist'),
            'mention-bookmark-address' => $this->address('bookmark/00000000000040008000000000000099/x'),
            'mention-shortlink-unknown' => $this->address('s/nosuchcode'),
            'mention-profile-unknown' => $this->address('profile/nobody'),
            'mention-actor-address' => $this->address('actor/bob'),
            'mention-static-page-address' => $this->address('pages/no-such-page'),
            'mention-file-address' => $this->address('file/00000000000040008000000000000013/photo.png'),
            'mention-annotation-list' => $post . '/annotations/',
            'mention-annotation-one' => $post . '/annotations/' . md5('reply'),
            'mention-feed-xml' => $this->address('feed.xml'),
            'mention-feed-rss-xml' => $this->address('rss.xml'),
            'mention-tag-address' => $this->address('tag/x'),
            'mention-search-address' => $this->address('search'),
            'mention-robots-address' => $this->address('robots.txt'),
            'mention-webmention-endpoint-address' => $this->address('webmention/'),
        ];
        $this->fetched();
        foreach ($taken as $case => $target) {
            $this->mention($case, $this->source($case, $target), $target, null);
        }
        foreach ($refused as $case => $target) {
            $this->mention($case, $this->source($case, $target), $target, 'target_not_found');
        }

        $fetched = $this->fetched();
        foreach (array_keys($refused) as $case) {
            $this->assertNotContains($case, $fetched, 'a mention of an address that takes none does not make the site fetch its source: ' . $case);
        }
        $this->assertContains('mention-post-public', $fetched, 'while a mention of a post is fetched');
        $this->assertSame(
            [
                'reply' => ['mention-post-public', 'mention-post-markdown-address', 'mention-post-fragment', 'mention-post-trailing-slash', 'mention-post-other-scheme', 'mention-view-address', 'mention-shortlink'],
                'mention' => ['mention-post-query'],
            ],
            $this->storedSources(self::POST),
            'the post holds a mention of each address that is its own, and none of another host, port or form'
        );
        $this->assertSame([], $this->stored(self::PRIVATE_POST), 'a post only its owner may read holds no mention');
    }

    /** A source the site may not fetch (a private address, another scheme) is refused before it is fetched; one that does not link to the target stores nothing. */
    public function testASourceThatIsNotAllowedOrDoesNotLinkIsRefusedAndStoresNothing(): void
    {
        $post = $this->address($this->seedPermalinkContent()['bob-public']);

        $this->mention('a loopback source', 'http://127.0.0.1:9/', $post, 'source_not_allowed');
        $this->mention('an ftp source', 'ftp://93.184.216.34/x', $post, 'source_not_allowed');
        $this->mention('a source that does not link', $this->source('no-link', $post, 'reply', 200, false), $post, 'no_link_found');
        $this->mention('the post itself over the other scheme', 'https' . substr($post, 4), $post, 'target_not_supported');

        $this->assertSame([], $this->stored(self::POST));
    }

    /** A like, a share and a mention are stored as their kind; the same source again is one annotation, and a source that has gone takes its annotation away. */
    public function testEachKindIsStoredAsItsKindAndASourceIsOneAnnotation(): void
    {
        $post = $this->address($this->seedPermalinkContent()['bob-public']);

        foreach (['like', 'share', 'mention', 'reply'] as $kind) {
            $this->mention($kind, $this->source('kind-' . $kind, $post, $kind), $post, null);
        }
        $this->mention('the same reply again', $this->source('kind-reply', $post), $post, null);
        $this->assertSame(
            ['like' => ['kind-like'], 'share' => ['kind-share'], 'mention' => ['kind-mention'], 'reply' => ['kind-reply']],
            array_filter($this->storedSources(self::POST))
        );

        $this->mention('the reply has gone', $this->source('kind-reply', $post, 'reply', 410, false), $post, null);
        $this->assertSame(['like' => ['kind-like'], 'share' => ['kind-share'], 'mention' => ['kind-mention']], array_filter($this->storedSources(self::POST)));
    }

    /**
     * A mention is received as nobody, whoever sent it: a sender's session cannot make a private post take a mention (nor tell the sender it exists), and a
     * mention sent with an administrator's session is a remote one.
     */
    public function testAMentionIsReceivedAsNobodyWhateverTheSendersSession(): void
    {
        $paths = $this->seedPermalinkContent();
        $post = $this->address($paths['bob-public']);
        $private = $this->address($paths['bob-owner']);
        $members = $this->address($paths['bob-site']);

        $this->fetched();
        $this->mention('the owner of a private post', $this->source('owner-cookie', $private), $private, 'target_not_found', 'owner');
        $this->mention('an administrator, a private post', $this->source('admin-private', $private), $private, 'target_not_found', 'admin');
        $this->mention('a member, a members-only post', $this->source('member-cookie', $members), $members, 'target_not_found', 'member');
        $this->assertSame([], $this->fetched(), 'no source of a mention of what a visitor may not see is fetched, whoever sends it');
        $this->assertSame([], $this->stored(self::PRIVATE_POST));
        $this->assertSame([], $this->stored('00000000000040008000000000000042'));

        $this->mention('an administrator, a public post', $this->source('admin-cookie', $post), $post, null, 'admin');
        $stored = array_values($this->stored(self::POST)['reply'] ?? []);
        $this->assertCount(1, $stored);
        $this->assertSame(self::SOURCES . 'admin-cookie', $stored[0]['permalink']);
        $this->assertFalse($stored[0]['made_here'], 'a mention is never one made on the site');
    }

    /**
     * The home page of a multi-user site has no page of its own to take a mention, and nothing is fetched for one; the endpoint stays open to senders on a
     * private site, which takes a mention of its public post.
     */
    public function testTheEndpointOnAMultiUserSiteAndOnAPrivateSite(): void
    {
        $post = $this->address($this->seedPermalinkContent()['bob-public']);

        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->single_user = false; $config->save(); return true;');
        $this->fetched();
        $this->mention('the home page', $this->source('home-multi', $this->address('')), $this->address(''), 'target_not_found');
        $this->mention('the stream', $this->source('content-multi', $this->address('content/all')), $this->address('content/all'), 'target_not_found');
        $this->assertSame([], $this->fetched(), 'a multi-user site\'s home page takes no mention: nothing is fetched');
        $this->runInSite('$config = \Idno\Core\Idno::site()->config(); $config->single_user = true; $config->walled_garden = true; $config->save(); return true;');

        $page = $this->site()->request('GET', 'webmention/');
        $this->assertSame(200, $page->status, 'the endpoint\'s page on a private site');
        $this->mention('a private site\'s public post', $this->source('walled-post', $post), $post, null);
        $this->mention('a private site, no fields', '', '', 'unknown_error');
        $this->assertSame(['reply' => ['walled-post']], $this->storedSources(self::POST));
    }

    /** The endpoint takes a POST; its own page answers GET, HEAD and OPTIONS, and no other method is served. */
    public function testTheEndpointTakesOnlyAPostAndShowsItsPage(): void
    {
        $head = $this->site()->request('HEAD', 'webmention/');
        $this->assertSame(200, $head->status);
        $this->assertSame('', $head->body);
        $this->assertSame(204, $this->site()->request('OPTIONS', 'webmention/')->status);
        $this->assertSame(404, $this->site()->request('PUT', 'webmention/', [], 'source=a&target=b')->status);
        $this->assertSame(404, $this->site()->request('DELETE', 'webmention/')->status);
    }
}
