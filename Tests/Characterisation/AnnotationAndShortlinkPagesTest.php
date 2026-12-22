<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Templating\PageNormaliser;

/**
 * The annotation pages (the list of a post's annotations and a single annotation, under a post's address and under `/view/<id>`) and the shortlink
 * (`/s/<code>`), over HTTP: who is shown what of a post that is not public, the forms and spellings each address is served in, the methods they refuse,
 * and where a shortlink sends each viewer. The seeded content is `PermalinkSiteCase`'s, with a reply and a like on each of Bob's posts and a short code.
 */
final class AnnotationAndShortlinkPagesTest extends PermalinkSiteCase
{
    protected const SHARED_SITE = true;

    /** The short code each seeded post is given. */
    private const CODES = ['bob-public' => 'bobpub', 'bob-site' => 'bobsite', 'bob-owner' => 'bobown', 'bob-draft' => 'bobdraft', 'cafe' => 'cafe1', 'status' => 'status1'];

    /** Bob's post of each state that is not public, and the viewers who may read it. */
    private const HIDDEN = [
        'bob-site' => ['member', 'owner', 'admin'],
        'bob-owner' => ['owner', 'admin'],
        'bob-draft' => ['owner', 'admin'],
    ];

    /** The words of the reply seeded on each of Bob's posts. */
    private const REPLY = 'Carol replies to Bob.';

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('AnnotationAndShortlinkPagesTest records no answer.');
    }

    /**
     * Adds a reply and a like on each of Bob's posts of the matrix (a like whose address is the site's own on the public one, as the site makes it for a
     * member's like), and the short code of the posts. Written to the records, with their time of change kept.
     */
    protected function seedSharedSite(): void
    {
        $paths = $this->seedPermalinkContent();
        $codes = json_encode(self::CODES, JSON_THROW_ON_ERROR);
        $posts = json_encode([
            'bob-public' => ['id' => '00000000000040008000000000000041', 'path' => $paths['bob-public']],
            'bob-site' => ['id' => '00000000000040008000000000000042', 'path' => $paths['bob-site']],
            'bob-owner' => ['id' => '00000000000040008000000000000043', 'path' => $paths['bob-owner']],
            'bob-draft' => ['id' => '00000000000040008000000000000044', 'path' => $paths['bob-draft']],
            'cafe' => ['id' => '00000000000040008000000000000046', 'path' => $paths['cafe']],
            'status' => ['id' => (string) $paths['ids']['status'], 'path' => $paths['status']],
        ], JSON_THROW_ON_ERROR);
        $code = <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $base = $site->config()->getURL();
        $codes = json_decode(%CODES%, true);
        $posts = json_decode(%POSTS%, true);
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $at = static fn (string $when): int => (int) strtotime($when . ' UTC');
        foreach ($posts as $name => $post) {
            $record = $store->findById('entities', $post['id']);
            if ($record === null) {
                throw new \RuntimeException('no record for ' . $name);
            }
            $record['shorturl'] = $codes[$name];
            if (str_starts_with($name, 'bob-')) {
                $url = $base . $post['path'];
                $reply = ['permalink' => 'https://example.org/carol/reply', 'owner_name' => 'Carol', 'owner_url' => 'https://example.org/carol', 'owner_image' => 'https://example.org/carol.png', 'content' => 'Carol replies to Bob.', 'time' => $at('2026-03-15 13:00:00'), 'title' => ''];
                $like = ['permalink' => 'https://example.org/dave/like', 'owner_name' => 'Dave', 'owner_url' => 'https://example.org/dave', 'owner_image' => 'https://example.org/dave.png', 'content' => '', 'time' => $at('2026-03-15 14:00:00'), 'title' => ''];
                $record['annotations'] = ['reply' => [$url . '/annotations/' . md5('reply') => $reply], 'like' => [$url . '/annotations/' . md5('like') => $like]];
                if ($name === 'bob-public') {
                    // a like the site made itself (a member's): its address is the annotation's own
                    $own = $url . '/annotations/' . md5('local');
                    $record['annotations']['like'][$own] = ['permalink' => $own, 'owner_name' => 'Erin', 'owner_url' => 'https://example.org/erin', 'owner_image' => 'https://example.org/erin.png', 'content' => '', 'time' => $at('2026-03-15 15:00:00'), 'title' => ''];
                }
            }
            $store->save('entities', $record);
        }

        return true;
        PHP;
        $this->assertTrue($this->runInSite(str_replace(['%CODES%', '%POSTS%'], [$this->literal($codes), $this->literal($posts)], $code)));
    }

    /** A catalogue of the list's title in `qaa`, a locale nothing ships (ISO 639 keeps it for private use), so no shipped language can shadow it (`Tests\Fixtures\TestCatalogue`). */
    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_TRANSLATIONS' => json_encode(['qaa' => ['Annotations on: %s' => 'Annotations sur : %s']], JSON_THROW_ON_ERROR)];
    }

    /** Catches: the title of the list of a post's annotations printed in English whatever the language of the request. */
    public function testTheListsTitleIsTranslated(): void
    {
        $list = $this->target('status') . '/annotations/';
        $translated = $this->site()->request('GET', $list, ['Accept-Language' => 'qaa']);
        $this->assertSame(200, $translated->status);
        $this->assertMatchesRegularExpression('#<title[^>]*>Annotations sur : #', $translated->body);
        $this->assertStringNotContainsString('Annotations sur', $this->site()->request('GET', $list)->body, 'another language is not given it');
    }

    /**
     * Whoever may not read a post is answered as for a post that is not there (the 410 page), in every form and at its `/view/<id>` address too, and is
     * sent none of its annotations; whoever may read it sees them.
     */
    public function testAPostsAnnotationsAreShownOnlyToThoseWhoMayReadThePost(): void
    {
        foreach (self::HIDDEN as $post => $readers) {
            foreach (['visitor', 'member', 'owner', 'admin'] as $viewer) {
                $reads = in_array($viewer, $readers, true);
                foreach (['/annotations/', '/annotations/' . md5('reply')] as $rest) {
                    $answer = $this->site()->request('GET', $this->target($post) . $rest, $this->asViewer($viewer));
                    $this->assertAnswered($reads, $answer, $post . $rest . ' for ' . $viewer);
                }
                foreach (['json', 'rss'] as $form) {
                    [$path, $headers] = self::form($this->target($post) . '/annotations/', $form);
                    $this->assertAnswered($reads, $this->site()->request('GET', $path, $this->asViewer($viewer, $headers)), $post . ' as ' . $form . ' for ' . $viewer);
                }
                $head = $this->site()->request('HEAD', $this->target($post) . '/annotations/', $this->asViewer($viewer));
                $this->assertSame($reads ? 200 : 410, $head->status, $post . ' as a HEAD for ' . $viewer);
            }
        }
        foreach (['visitor' => false, 'owner' => true] as $viewer => $reads) {
            $answer = $this->site()->request('GET', '/view/00000000000040008000000000000044/annotations/', $this->asViewer($viewer));
            $this->assertAnswered($reads, $answer, 'the draft\'s view address for ' . $viewer);
        }
    }

    /** A post that is not there, or was deleted, has no annotations for anyone: an owner and an administrator included. */
    public function testTheAnnotationsOfAPostThatIsNotThereAreGone(): void
    {
        $cases = [
            ['missing-slug', '/annotations/', 'visitor', 'html'],
            ['missing-slug', '/annotations/', 'visitor', 'json'],
            ['missing-slug', '/annotations/' . md5('reply'), 'visitor', 'html'],
            ['deleted', '/annotations/', 'visitor', 'html'],
            ['deleted', '/annotations/' . md5('reply'), 'owner', 'html'],
            ['deleted', '/annotations/', 'admin', 'html'],
        ];
        foreach ($cases as [$post, $rest, $viewer, $form]) {
            [$path, $headers] = self::form($this->target($post) . $rest, $form);
            $this->assertSame(410, $this->site()->request('GET', $path, $this->asViewer($viewer, $headers))->status, $post . $rest . ' as ' . $form . ' for ' . $viewer);
        }
        foreach (['/annotations/', '/annotations/' . md5('reply')] as $rest) {
            $this->assertSame(410, $this->site()->request('GET', '/view/00000000000040008000000000000999' . $rest)->status, 'an id no post has' . $rest);
        }
    }

    /** The list and a single annotation are served as a page, as data, as a feed and as Markdown, each with its own type; a single annotation's page shows that one alone. */
    public function testTheListAndASingleAnnotationAreServedInEachForm(): void
    {
        $types = ['html' => 'text/html', 'json' => 'application/json', 'rss' => 'application/rss+xml', 'markdown' => 'text/markdown'];
        $reply = 'Carol replies: hello to you too.';
        foreach (['/annotations/', '/annotations/' . md5('reply')] as $rest) {
            foreach ($types as $form => $type) {
                [$path, $headers] = self::form($this->target('status') . $rest, $form);
                $answer = $this->site()->request('GET', $path, $headers);
                $this->assertSame(200, $answer->status, $rest . ' as ' . $form);
                $this->assertStringStartsWith($type, (string) $answer->header('Content-Type'), $rest . ' as ' . $form);
                // (the feed of one annotation is the post's own: an item for the post)
                if ($form !== 'rss' || $rest === '/annotations/') {
                    $this->assertStringContainsString($reply, html_entity_decode($answer->body, ENT_QUOTES), $rest . ' as ' . $form);
                }
            }
        }
        [$path, $headers] = self::form($this->target('status') . '/annotations/', 'accept-activitypub');
        $this->assertSame(406, $this->site()->request('GET', $path, $headers)->status, 'the list has no ActivityPub form');

        $like = $this->site()->request('GET', $this->target('status') . '/annotations/' . md5('like'));
        $this->assertSame(200, $like->status, 'a like');
        $this->assertStringContainsString('https://example.org/dave', $like->body, 'the like is shown');
        $this->assertStringNotContainsString($reply, html_entity_decode($like->body, ENT_QUOTES), 'and not the reply');

        $signed = $this->target('bob-public') . '/annotations/';
        $answer = $this->site()->request('GET', $signed, self::signedHeadersFor('bob', $this->bobsKey(), $signed));
        $this->assertSame(200, $answer->status, 'a signed request');
        $this->assertSame('application/json', $answer->header('Content-Type'), 'a signed request is answered as data');
        $this->assertStringContainsString(self::REPLY, $answer->body);
    }

    /** Catches: an address of the annotations that a small change of spelling breaks, or one that is a server error. */
    public function testTheAnnotationAddressesInEachSpelling(): void
    {
        $status = $this->target('status');
        $cafe = $this->target('cafe') . '/annotations/';
        $cases = [
            'the list with no trailing slash' => [$status . '/annotations', 404],
            'the list with two trailing slashes' => [$status . '/annotations//', 200],
            'one annotation with a trailing slash' => [$status . '/annotations/' . md5('reply') . '/', 200],
            'the list at the view address' => ['/view/' . $this->seedPermalinkContent()['ids']['status'] . '/annotations/', 200],
            'one annotation at the view address' => ['/view/' . $this->seedPermalinkContent()['ids']['status'] . '/annotations/' . md5('reply'), 200],
            'the view address with no trailing slash' => ['/view/' . $this->seedPermalinkContent()['ids']['status'] . '/annotations', 404],
            'a year that is no year' => ['/20x6/' . basename($status) . '/annotations/', 404],
            'a non-ASCII slug with lower-case escapes' => [(string) preg_replace_callback('/%[0-9A-F]{2}/', static fn (array $m): string => strtolower($m[0]), $cafe), 200],
            'a non-ASCII slug unescaped' => [rawurldecode($cafe), 200],
            'a slug that is not UTF-8' => ['/2026/%FF/annotations/', 410],
            'a slug that is a NUL' => ['/2026/%00/annotations/', 404],
        ];
        foreach ($cases as $what => [$path, $expected]) {
            $this->assertSame($expected, $this->site()->request('GET', $path)->status, $what);
        }
        $head = $this->site()->request('HEAD', $status . '/annotations/');
        $this->assertSame(200, $head->status, 'a HEAD of the list');
        $this->assertSame('', $head->body, 'a HEAD of the list has no body');
        $this->assertStringContainsString('Café notes', html_entity_decode($this->site()->request('GET', rawurldecode($cafe))->body, ENT_QUOTES), 'the non-ASCII slug names its post');
    }

    /** The annotation pages take GET and HEAD alone: a write to them is not found and changes nothing, with the form token of the post's owner too. */
    public function testAWriteToTheAnnotationPagesIsNotFoundAndChangesNothing(): void
    {
        $list = $this->target('status') . '/annotations/';
        $before = $this->entitiesFingerprint();
        foreach ([['POST', $list], ['POST', $list . md5('reply')], ['PUT', $list], ['DELETE', $list]] as [$method, $path]) {
            $answer = $this->site()->request($method, $path, [], $method === 'DELETE' ? null : ['body' => 'x']);
            $this->assertSame(404, $answer->status, $method . ' ' . $path);
            $this->assertNull($answer->header('Location'), $method . ' ' . $path);
        }
        $token = $this->tokenOf('owner');
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $answer = $this->site()->request($method, $this->target('bob-public') . '/annotations/?__bTk=' . $token, $this->asViewer('owner'), $method === 'DELETE' ? null : ['__bTk' => $token]);
            $this->assertSame(404, $answer->status, $method . ' with the form token');
        }
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing was changed');
    }

    /** A request whose Host is no host name is refused before any page runs. */
    public function testARequestWithAMalformedHostIsRefused(): void
    {
        foreach ([$this->target('status') . '/annotations/', $this->target('status') . '/annotations/' . md5('reply'), '/s/' . self::CODES['bob-public']] as $path) {
            $answer = $this->site()->request('GET', $path, ['Host' => 'bad host!']);
            $this->assertSame(400, $answer->status, $path);
            $this->assertNull($answer->header('Location'), $path);
        }
    }

    /** A script's GET (`X-Requested-With`) is answered as the same request a browser makes: the list of annotations, one annotation and a shortlink. */
    public function testAnXhrRequestIsAnsweredAsThePlainRequestIs(): void
    {
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        foreach ([$this->target('status') . '/annotations/', $this->target('status') . '/annotations/' . md5('reply'), '/s/' . self::CODES['bob-public']] as $path) {
            $plain = $this->site()->request('GET', $path);
            $answer = $this->site()->request('GET', $path, $xhr);
            $this->assertSame($plain->status, $answer->status, $path);
            foreach (['Content-Type', 'Location', 'Cache-Control'] as $header) {
                $this->assertSame($plain->header($header), $answer->header($header), $path . ': ' . $header);
            }
            $this->assertSame(PageNormaliser::normalise($plain->body, $this->baseUrl(), true), PageNormaliser::normalise($answer->body, $this->baseUrl(), true), $path . ': the body');
        }
    }

    /** A shortlink sends whoever may read the post to the post's address, for good; for anyone else it is gone, and says nothing of where the post is. */
    public function testAShortlinkSendsThoseWhoMayReadThePostToItAndNobodyElse(): void
    {
        $everyone = ['visitor', 'member', 'owner', 'admin'];
        $posts = ['bob-public' => $everyone, 'cafe' => $everyone] + self::HIDDEN;
        foreach ($posts as $post => $readers) {
            foreach (['visitor', 'member', 'owner', 'admin'] as $viewer) {
                $answer = $this->site()->request('GET', '/s/' . self::CODES[$post], $this->asViewer($viewer));
                $why = $post . ' for ' . $viewer;
                if (in_array($viewer, $readers, true)) {
                    $this->assertSame(301, $answer->status, $why);
                    $this->assertSame($this->baseUrl() . ltrim($this->target($post), '/'), $answer->header('Location'), $why);
                } else {
                    $this->assertSame(410, $answer->status, $why);
                    $this->assertNull($answer->header('Location'), $why);
                    $this->assertStringNotContainsString(basename($this->target($post)), $answer->body, $why . ': the post\'s address is not given away');
                }
            }
        }
    }

    /** What a shortlink answers in each spelling and method: an unknown code is gone, the form asked for is kept, any other query is dropped. */
    public function testAShortlinkInEachSpellingAndMethod(): void
    {
        $code = '/s/' . self::CODES['bob-public'];
        $post = $this->baseUrl() . ltrim($this->target('bob-public'), '/');
        $cases = [
            'an unknown code' => ['GET', '/s/nosuchcode', [], 410, null],
            'a HEAD' => ['HEAD', $code, [], 301, $post],
            'a HEAD of an unknown code' => ['HEAD', '/s/nosuchcode', [], 410, null],
            'a double slash' => ['GET', '/' . $code, [], 301, $post],
            'a trailing slash' => ['GET', $code . '/', [], 301, $post],
            'a code with an underscore' => ['GET', '/s/bob_pub', [], 404, null],
            'a code with a dash' => ['GET', '/s/bob-pub', [], 410, null],
            'no code' => ['GET', '/s/', [], 404, null],
            'ActivityPub asked for' => ['GET', $code, ['Accept' => 'application/activity+json'], 301, $post . '?_t=activitypub'],
            'the data asked for' => ['GET', $code . '?_t=json', [], 301, $post . '?_t=json'],
            'another query' => ['GET', $code . '?x=1', [], 301, $post],
        ];
        foreach ($cases as $what => [$method, $path, $headers, $status, $location]) {
            $answer = $this->site()->request($method, $path, $headers);
            $this->assertSame($status, $answer->status, $what);
            $this->assertSame($location, $answer->header('Location'), $what);
        }

        $signed = $this->site()->request('GET', $code, self::signedHeadersFor('bob', $this->bobsKey(), $code));
        $this->assertSame(301, $signed->status, 'a signed request is given the redirect\'s status');
        $this->assertSame('application/json', $signed->header('Content-Type'), 'and is told where to go as data');
        $this->assertSame(['location' => $post . '?_t=json'], $signed->json());

        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $answer = $this->site()->request($method, $code, [], $method === 'DELETE' ? null : ['x' => 'y']);
            $this->assertSame(404, $answer->status, $method);
            $this->assertNull($answer->header('Location'), $method);
        }
    }

    private function assertAnswered(bool $reads, SiteResponse $answer, string $why): void
    {
        if ($reads) {
            $this->assertSame(200, $answer->status, $why);
            $this->assertStringContainsString(self::REPLY, $answer->body, $why);
        } else {
            $this->assertSame(410, $answer->status, $why);
            $this->assertStringNotContainsString(self::REPLY, $answer->body, $why);
        }
    }
}
