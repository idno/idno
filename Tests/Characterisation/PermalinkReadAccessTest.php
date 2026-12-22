<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * Who a post's own page is shown to, over HTTP, in each form it can be asked for in: a public post to everyone; a post for the members to
 * members; a post private to its owner, and a draft, to the owner and an administrator only. Whoever may not read a post is answered as for a
 * post that is not there, and is sent none of its words. The seeded content is `PermalinkSiteCase`'s.
 */
final class PermalinkReadAccessTest extends PermalinkSiteCase
{
    protected const SHARED_SITE = true;

    /** The forms a post is asked for in here: the page, the data, the feed, Markdown by its three spellings. */
    private const FORMS = ['html', 'json', 'jsonp', 'rss', 'md', 'markdown', 'accept-markdown'];

    /** Bob's post of each state: words only it holds, and the viewers who may read it. */
    private const POSTS = [
        'bob-public' => ['Bob publishes a note anyone can read', ['visitor', 'member', 'owner', 'admin']],
        'bob-site' => ['Bob writes a note for the members of the site', ['member', 'owner', 'admin']],
        'bob-owner' => ['Bob keeps a note to himself', ['owner', 'admin']],
        'bob-draft' => ['Bob has a draft he has not published', ['owner', 'admin']],
    ];

    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('PermalinkReadAccessTest records no answer.');
    }

    protected function seedSharedSite(): void
    {
        $this->seedPermalinkContent();
    }

    /** A private post or a draft that one form of the page gave away (the feed, the Markdown) would be published to whoever asked that way. */
    public function testAPostIsShownInEveryFormToThoseWhoMayReadItAndToNobodyElse(): void
    {
        foreach (self::POSTS as $post => [$words, $readers]) {
            foreach (['visitor', 'member', 'owner', 'admin'] as $viewer) {
                foreach (self::FORMS as $form) {
                    [$path, $headers] = self::form($this->target($post), $form);
                    $answer = $this->site()->request('GET', $path, $this->asViewer($viewer, $headers));
                    $why = $post . ' for ' . $viewer . ' as ' . $form;
                    if (in_array($viewer, $readers, true)) {
                        $this->assertSame(200, $answer->status, $why);
                        $this->assertStringContainsString($words, $answer->body, $why);
                    } else {
                        $this->assertSame(410, $answer->status, $why);
                        $this->assertStringNotContainsString($words, $answer->body, $why);
                    }
                }
                $head = $this->site()->request('HEAD', $this->target($post), $this->asViewer($viewer));
                $this->assertSame(in_array($viewer, $readers, true) ? 200 : 410, $head->status, $post . ' for ' . $viewer . ' as a HEAD');
            }
        }
    }

    /** A deleted post, and an address no post has, are gone for everyone: an administrator included. */
    public function testAPostThatIsNotThereIsGoneForEveryone(): void
    {
        foreach (['deleted', 'missing-slug'] as $absent) {
            foreach (['visitor', 'member', 'owner', 'admin'] as $viewer) {
                foreach (['html', 'json'] as $form) {
                    [$path, $headers] = self::form($this->target($absent), $form);
                    $answer = $this->site()->request('GET', $path, $this->asViewer($viewer, $headers));
                    $this->assertSame(410, $answer->status, $absent . ' for ' . $viewer . ' as ' . $form);
                    $this->assertStringNotContainsString('Bob wrote a note and then deleted it', $answer->body);
                }
            }
        }
    }

    /** A browser or a feed reader that holds a current copy is told so, and one that holds an old copy is sent the page: never 304 for a post it may not read. */
    public function testAConditionalRequestIsAnsweredFromThePostsLastChange(): void
    {
        $article = $this->target('article');
        $changed = (int) strtotime(self::UPDATED . ' UTC');
        $date = static fn (int $time): string => gmdate('D, d M Y H:i:s', $time) . ' GMT';
        $before = ['If-Modified-Since' => $date($changed - 86400)];
        $after = ['If-Modified-Since' => $date($changed + 86400)];

        $answer = $this->site()->request('GET', $article, $before);
        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('A longer article about templates', $answer->body);
        $this->assertNotModified($this->site()->request('GET', $article, $after));
        $answer = $this->site()->request('GET', $article, $before + ['Accept' => 'text/markdown']);
        $this->assertSame(200, $answer->status);
        $this->assertStringContainsString('text/markdown', (string) $answer->header('Content-Type'));
        $this->assertNotModified($this->site()->request('GET', $article, $after + ['Accept' => 'text/markdown']));
        $this->assertNotModified($this->site()->request('HEAD', $article, $after));

        $answer = $this->site()->request('GET', $article, ['If-Modified-Since' => 'not a date at all']);
        $this->assertSame(200, $answer->status, 'a date that is none is ignored');
        $this->assertStringContainsString('A longer article about templates', $answer->body);

        $this->assertSame(410, $this->site()->request('GET', $this->target('bob-site'), $after)->status, 'the lookup comes before the date');
        $this->assertNotModified($this->site()->request('GET', $this->target('bob-site'), $this->asViewer('member', $after)));
    }

    /** A request whose Host is no host name is refused before the post is looked up. */
    public function testARequestWithAMalformedHostIsRefused(): void
    {
        $note = $this->target('status');
        $this->assertSame(400, $this->site()->request('GET', $note, ['Host' => 'bad host!'])->status);
        $this->assertSame(400, $this->site()->request('GET', $note . '.md', ['Host' => 'bad host!'])->status);
    }

    private function assertNotModified(SiteResponse $answer): void
    {
        $this->assertSame(304, $answer->status);
        $this->assertSame('', $answer->body);
        $this->assertStringContainsStringIgnoringCase('accept', (string) $answer->header('Vary'));
    }
}
