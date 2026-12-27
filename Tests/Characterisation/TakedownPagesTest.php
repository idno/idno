<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * What a visitor, another member, the author and an administrator get of a post the moderators took down, over HTTP: nobody but them reads it, it is in no
 * listing, feed, tag, search or export of the site, its author can neither change nor delete it through a page, a signed request or Micropub, and it is back
 * exactly as it was when it is restored. A member banned with the profile hidden has no profile page. Each test starts a site of its own.
 */
final class TakedownPagesTest extends PrivateSiteTestCase
{
    private const PASSWORD = 'correct-horse-battery-9';

    private string $marker = '';

    /** @var array<string, ?string> the cookie of each viewer (null: a visitor) */
    private array $cookies = [];

    /** Ada (administrator), Bob (author) and Carol (another member), and Bob's published post; returns its id. */
    private function seed(): string
    {
        $this->cookies['admin'] = $this->registerUser('ada');
        $this->addUser('bob');
        $this->addUser('carol');
        $this->cookies['author'] = $this->loginCookie('bob', self::PASSWORD);
        $this->cookies['member'] = $this->loginCookie('carol', self::PASSWORD);
        $this->cookies['visitor'] = null;
        $this->marker = 'Zebra' . bin2hex(random_bytes(5));
        $this->publishStatus($this->cookies['author'], $this->marker . ' stripes #zebratag');

        return $this->postId();
    }

    /** The id of the post whose text holds the test's marker, or an empty string when there is none. */
    private function postId(): string
    {
        return (string) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); foreach (\IdnoPlugins\Status\Status::get([], [], 100) ?: [] as $s) {'
            . ' if (str_contains((string) $s->body, ' . $this->literal($this->marker) . ')) { return $s->getID(); } } return "";'
        );
    }

    /** Takes the post down (or hides it), as the moderators' code does, as an administrator who is not its author. */
    private function takeDown(string $id, string $status = 'removed'): void
    {
        $this->assertTrue((bool) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $e = \Idno\Common\Entity::getByID(' . $this->literal($id) . '); $e->moderate(' . $this->literal($status) . '); return (bool) $e->save(true);'
        ));
    }

    /**
     * What is stored of the post with the id, read without access checks.
     *
     * @return array{status: ?string, access: mixed, body: ?string, moderation: string} what is stored of the post, whoever asks
     */
    private function stored(string $id): array
    {
        return (array) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $e = \Idno\Common\Entity::getByID(' . $this->literal($id) . '); if (!$e) { return ["gone" => true]; }'
            . ' return ["status" => $e->getPublishStatus(), "access" => (string) $e->access, "body" => $e->body, "moderation" => $e->getModerationStatus()];'
        );
    }

    /**
     * Makes a request as one of the test's viewers (their cookie, if they have one), with any extra headers and body.
     *
     * @param string $viewer Which viewer: a key of the viewers' cookies.
     * @param string $method The HTTP method.
     * @param string $path The path on the site.
     * @param array<string, string> $headers Extra request headers, by name.
     * @param string|array<string, string>|null $body The body to send, or null for none.
     * @return SiteResponse The site's answer.
     */
    private function request(string $viewer, string $method, string $path, array $headers = [], string|array|null $body = null): SiteResponse
    {
        $cookie = $this->cookies[$viewer];

        return $this->site()->request($method, $path, ($cookie === null ? [] : ['Cookie' => $cookie]) + $headers, $body);
    }

    /**
     * Every address that lists, feeds, searches or shows the post.
     *
     * @return list<string> every address that lists, feeds, searches or shows the post
     */
    private function addresses(string $permalink, string $id): array
    {
        return [
            $permalink, $permalink . '?_t=json', $permalink . '?_t=rss', $permalink . '?_t=markdown', '/view/' . $id, '/view/' . $id . '?_t=json',
            '/', '/?_t=json', '/?_t=rss', '/?_t=jsonfeed', '/feed.xml', '/feed?_t=json', '/content/all/', '/content/all/?_t=json', '/content/status/',
            '/profile/bob', '/profile/bob?_t=json', '/profile/bob?_t=rss', '/profile/bob/status',
            '/tag/zebratag', '/tag/zebratag?_t=rss', '/tag/zebratag?_t=json',
            '/?q=' . $this->marker, '/?q=' . $this->marker . '&_t=json', '/?q=' . $this->marker . '&_t=rss', '/search/?q=' . $this->marker,
        ];
    }

    // Catches: a removed post that is still in a page, a feed, a tag, a search or the site's JSON for a visitor or another member (or its own page).
    public function testARemovedPostIsInNoPageFeedTagOrSearchForAVisitorOrAnotherMember(): void
    {
        $id = $this->seed();
        $permalink = (string) parse_url((string) $this->site()->request('GET', '/view/' . $id)->header('Location') ?: '', PHP_URL_PATH);
        if ($permalink === '') {
            $permalink = '/view/' . $id;
        }
        $shown = 0;
        foreach (['/', '/?_t=rss', '/content/all/', '/profile/bob', '/tag/zebratag', '/?q=' . $this->marker, $permalink] as $page) {
            $shown += str_contains($this->request('visitor', 'GET', $page)->body, $this->marker) ? 1 : 0;
        }
        $this->assertGreaterThanOrEqual(5, $shown, 'control: before the takedown the post is on its page and in the listings');

        $this->takeDown($id);

        foreach (['visitor', 'member'] as $viewer) {
            foreach ($this->addresses($permalink, $id) as $page) {
                $answer = $this->request($viewer, 'GET', $page);
                $this->assertStringNotContainsString($this->marker . ' stripes', $answer->body, "$viewer: a removed post is not on $page");
                $this->assertLessThan(500, $answer->status, "$viewer: $page");
            }
            $this->assertContains($this->request($viewer, 'GET', $permalink)->status, [403, 404, 410], $viewer);
            $this->assertContains($this->request($viewer, 'GET', $permalink, ['Accept' => 'application/activity+json'])->status, [403, 404, 406, 410], $viewer . ': not as ActivityPub either');
        }
        // (the outbox of the member's actor only lists what is published)
        $outbox = $this->request('visitor', 'GET', '/actor/bob/outbox?page=1', ['Accept' => 'application/activity+json']);
        $this->assertStringNotContainsString($this->marker, $outbox->body);
    }

    // Catches: an administrator or the author being unable to see the post, or the notice that says why it is not up being missing.
    public function testTheAuthorAndAnAdministratorSeeARemovedPostWithANotice(): void
    {
        $id = $this->seed();
        $permalink = '/view/' . $id;
        $this->takeDown($id);

        foreach (['author', 'admin'] as $viewer) {
            $page = $this->request($viewer, 'GET', $permalink);
            $this->assertSame(200, $page->status, $viewer);
            $this->assertStringContainsString($this->marker, $page->body, $viewer);
            $this->assertStringContainsString('idno-moderated-banner', $page->body, $viewer . ' is told it was taken down');
        }
        $this->takeDown($id, 'hidden');
        $this->assertStringContainsString('idno-moderated-banner', $this->request('admin', 'GET', $permalink)->body);
        $this->assertStringNotContainsString('idno-moderated-banner', $this->request('author', 'GET', '/view/' . $this->seedOther())->body, 'control: a post that is up has no notice');
    }

    /** Publishes a second post that stays up, as a control, and returns its id. */
    private function seedOther(): string
    {
        $this->publishStatus($this->cookies['author'], 'Another post, up');
        $this->marker = 'Another post, up';

        return $this->postId();
    }

    /** The id of a new post of Bob's that is up, with the given words. */
    private function newPost(string $words): string
    {
        $this->marker = $words;
        $this->publishStatus($this->cookies['author'], $words);

        return $this->postId();
    }

    /** Issues Bob a Micropub token that may create, update and delete. */
    private function micropubToken(): string
    {
        return (string) $this->runInSite(
            '$m = \Idno\Entities\User::getByHandle("bob"); return \Idno\Core\Idno::container()->get(\IdnoPlugins\IndiePub\Service\Tokens::class)'
            . '->issue($m, new \IdnoPlugins\IndiePub\Service\Grant($m->getID(), "https://client.example/", "https://client.example/cb", "create update delete"));'
        );
    }

    /** The public address of the post with the id. */
    private function addressOf(string $id): string
    {
        return (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $e = \Idno\Common\Entity::getByID(' . $this->literal($id) . '); return $e->getDisplayURL();');
    }

    // Catches: the author editing a removed post back into view, or changing it, through the form or a signed request (Micropub has no update). Each route has its own control: it changes a post that is up.
    public function testTheAuthorCannotEditARemovedPostThroughThePageOrASignedRequest(): void
    {
        $this->seed();
        $token = $this->tokenFor('author');
        $key = $this->apiKeyOf('bob');
        $routes = [
            'the form' => fn (string $id, string $words) => $this->request('author', 'POST', '/status/edit/' . $id . '?__bTk=' . $token, [], ['body' => $words, 'access' => 'PUBLIC', 'publish_status' => 'published']),
            'a signed request' => fn (string $id, string $words) => $this->site()->request('POST', '/status/edit/' . $id . '?x=1', self::signedHeadersFor('bob', $key, '/status/edit/' . $id . '?x=1'), ['body' => $words, 'access' => 'PUBLIC']),
        ];
        $n = 0;
        foreach ($routes as $name => $edit) {
            $n++;
            $up = $this->newPost('Edit control ' . $n . ' ' . bin2hex(random_bytes(3)));
            $edit($up, 'Changed on ' . $name);
            $this->assertStringContainsString('Changed on ' . $name, (string) $this->stored($up)['body'], "control: $name changes a post that is up");

            $removed = $this->newPost('Edit removed ' . $n . ' ' . bin2hex(random_bytes(3)));
            $this->takeDown($removed);
            $before = $this->stored($removed);
            $edit($removed, 'Changed removed on ' . $name);
            $this->assertSame($before, $this->stored($removed), "$name: nothing of the removed post changed, and it was not published");
            $this->assertSame('removed', $before['status']);
        }
        $this->assertNotSame(200, $this->request('visitor', 'GET', '/view/' . $removed)->status, 'and it is still not up');
    }

    // Catches: the author deleting the evidence through the delete page, the older delete address, a signed request or Micropub; each route has a control that deletes a post that is up, and an administrator who is not the author can delete the removed one.
    public function testTheAuthorCannotDeleteARemovedPostByAnyRouteButAnAdministratorCan(): void
    {
        $this->seed();
        $token = $this->tokenFor('author');
        $key = $this->apiKeyOf('bob');
        $micropub = $this->micropubToken();
        $routes = [
            'the delete page' => fn (string $id) => $this->request('author', 'POST', '/status/delete/' . $id . '?__bTk=' . $token, ['Referer' => $this->baseUrl()]),
            'the delete address of any post' => fn (string $id) => $this->request('author', 'POST', '/delete/' . $id . '?__bTk=' . $token, ['Referer' => $this->baseUrl()]),
            'a signed request' => fn (string $id) => $this->site()->request('POST', '/status/delete/' . $id . '?x=1', self::signedHeadersFor('bob', $key, '/status/delete/' . $id . '?x=1')),
            'a signed DELETE of the permalink' => fn (string $id) => $this->site()->request('DELETE', (string) parse_url($this->addressOf($id), PHP_URL_PATH) . '?x=1', self::signedHeadersFor('bob', $key, (string) parse_url($this->addressOf($id), PHP_URL_PATH) . '?x=1')),
            'Micropub' => fn (string $id) => $this->site()->request('POST', 'micropub/endpoint', ['Authorization' => 'Bearer ' . $micropub], ['action' => 'delete', 'url' => $this->addressOf($id)]),
        ];
        $n = 0;
        foreach ($routes as $name => $delete) {
            $n++;
            $up = $this->newPost('Delete control ' . $n . ' ' . bin2hex(random_bytes(3)));
            $delete($up);
            $this->assertArrayHasKey('gone', $this->stored($up), "control: $name deletes a post that is up");

            $removed = $this->newPost('Delete removed ' . $n . ' ' . bin2hex(random_bytes(3)));
            $this->takeDown($removed);
            $delete($removed);
            $this->assertArrayNotHasKey('gone', $this->stored($removed), "$name: the author deleted nothing");
            $this->request('admin', 'POST', '/status/delete/' . $removed . '?__bTk=' . $this->tokenFor('admin'), ['Referer' => $this->baseUrl()]);
            $this->assertArrayHasKey('gone', $this->stored($removed), 'an administrator who is not the author deletes it');
        }
    }

    // Catches: restoring a post leaving it hidden, or changing what it was (a draft coming back published, a members-only post public).
    public function testRestoringBringsTheSamePostBackToItsPage(): void
    {
        $id = $this->seed();
        $before = $this->stored($id);
        $this->takeDown($id);
        $this->assertNotSame(200, $this->request('visitor', 'GET', '/view/' . $id)->status);

        $this->assertTrue((bool) $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $e = \Idno\Common\Entity::getByID(' . $this->literal($id) . '); $e->unmoderate(); return (bool) $e->save(true);'
        ));

        $this->assertSame($before, $this->stored($id) + ['moderation' => ''] + $before, 'the status, the access and the words are what they were');
        $this->assertStringContainsString($this->marker, $this->request('visitor', 'GET', '/view/' . $id)->body);
        $this->assertStringContainsString($this->marker, $this->request('visitor', 'GET', '/?_t=rss')->body);
    }

    // Catches: a profile that a ban was meant to hide answering to visitors, WebFinger finding a banned member, and a profile that was not hidden disappearing.
    public function testABannedMemberIsNotFoundByWebfingerAndAHiddenProfileIsNotFound(): void
    {
        $this->seed();
        $host = (string) parse_url($this->baseUrl(), PHP_URL_HOST);
        $finger = fn (string $handle) => $this->site()->request('GET', '.well-known/webfinger?resource=' . rawurlencode('acct:' . $handle . '@' . $host), ['Accept' => 'application/jrd+json'])->status;
        $this->assertSame(200, $finger('bob'), 'control: WebFinger finds a member');
        $ban = fn (string $handle, bool $hide) => $this->assertTrue((bool) $this->runInSite(
            '$by = \Idno\Entities\User::getByHandle("ada"); $u = \Idno\Entities\User::getByHandle(' . $this->literal($handle) . '); return $u->ban("test", $by->getID(), ' . ($hide ? 'true' : 'false') . ') && $u->save(true);'
        ));

        $ban('bob', false);
        $this->assertSame(404, $finger('bob'), 'a banned member is not found');
        $this->assertSame(200, $this->request('visitor', 'GET', '/profile/bob')->status, 'a profile that is not hidden stays');

        $ban('carol', true);
        $this->assertSame(404, $this->request('visitor', 'GET', '/profile/carol')->status);
        $this->assertSame(404, $this->request('visitor', 'GET', '/profile/carol?_t=json')->status);
        $this->assertSame(404, $this->request('member', 'GET', '/profile/carol')->status);
        $this->assertSame(200, $this->request('admin', 'GET', '/profile/carol')->status, 'an administrator still sees it');
        $this->assertSame(410, $this->request('visitor', 'GET', '/view/' . $this->idOfMember('carol'))->status, 'the member\'s record address is no way around it');
        $mentions = fn (string $viewer) => array_column((array) $this->request($viewer, 'GET', '/search/mentions.json?q=car', ['X-Requested-With' => 'XMLHttpRequest'])->json(), 'username');
        $this->assertNotContains('carol', $mentions('member'), 'the mention search leaves a hidden member out');
        $this->assertContains('carol', $mentions('admin'), 'and lists them for an administrator');
    }

    /** The record id of the member with the handle. */
    private function idOfMember(string $handle): string
    {
        return (string) $this->runInSite('return \\Idno\\Entities\\User::getByHandle(' . $this->literal($handle) . ')->getID();');
    }

    /**
     * Fetches a form token for the viewer's session.
     *
     * @param string $viewer Which viewer: a key of the viewers' cookies.
     * @return string The token, 64 hexadecimal characters.
     */
    private function tokenFor(string $viewer): string
    {
        $answer = $this->request($viewer, 'GET', '/service/security/csrftoken/', ['X-Requested-With' => 'XMLHttpRequest']);
        $this->assertSame(200, $answer->status);
        $decoded = json_decode(trim($answer->body), true);

        $token = is_array($decoded) ? (string) ($decoded['token'] ?? $decoded['csrf'] ?? reset($decoded)) : trim($answer->body);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $token);

        return $token;
    }
}
