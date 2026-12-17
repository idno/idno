<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Tests;

/**
 * What members and visitors do with video posts over HTTP.
 */
final class VideoPagesTest extends VideoSiteTestCase
{
    private const YOUTUBE = ['video_source' => 'link', 'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=30', 'video_provider' => 'youtube', 'video_id' => 'dQw4w9WgXcQ', 'video_start' => 30];

    // Catches: a video post stored by Idno 1.9 not being drawn after the upgrade, or the page missing the microformat that names the video.
    public function testAVideoStoredByAnOlderIdnoIsDrawnWithItsPlayerAndAMicroformatsLink(): void
    {
        $this->member('alice');
        $video = $this->storedVideo('alice', 'My <b>holiday</b>', self::YOUTUBE);

        $page = $this->get(parse_url($video['url'], PHP_URL_PATH));

        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?start=30"', $page->body);
        $this->assertStringContainsString('class="u-video"', $page->body);
        $this->assertStringContainsString('h-entry', $page->body);
        $this->assertStringNotContainsString('My <b>holiday</b>', $page->body, 'a title is escaped where it is printed');
        $this->assertStringContainsString('IdnoPlugins/Video/css/video.css', $page->body, 'the plugin loads its style where a video is drawn');
        $this->assertStringNotContainsString('video-player.min.js', $page->body, 'a frame needs no stream script');
    }

    // Catches: a stored record that was changed by hand (a quote in the id, another host, an address that is not http) becoming markup, and the plugin's files loading on pages that show no video.
    public function testAStoredRecordThatIsNotAVideoAddressIsOnlyALinkAndOtherPagesLoadNoVideoFiles(): void
    {
        $this->member('alice');
        $bad = $this->storedVideo('alice', 'Tampered', ['video_source' => 'link', 'video_url' => 'javascript:alert(1)', 'video_provider' => 'youtube', 'video_id' => 'x" onload="alert(1)']);
        $other = $this->storedVideo('alice', 'Another host', ['video_source' => 'link', 'video_url' => 'https://evil.example/', 'video_provider' => 'peertube', 'video_id' => 'abc', 'video_host' => '127.0.0.1']);

        foreach ([$bad, $other] as $stored) {
            $page = $this->get(parse_url($stored['url'], PHP_URL_PATH));
            $this->assertSame(200, $page->status);
            $this->assertStringNotContainsString('<iframe', $page->body);
            $this->assertStringNotContainsString('onload=', $page->body);
            $this->assertStringNotContainsString('javascript:alert', $page->body);
        }
        $this->assertStringNotContainsString('IdnoPlugins/Video/', $this->get('account/settings/', 'alice')->body, 'a page with no video loads no video files');
    }

    // Catches: a member whose video address is refused still getting a post, a post saved without the form token, and another member or a visitor changing or deleting a video.
    public function testOnlyTheOwnerPostsChangesAndDeletesAVideoAndOnlyWithTheFormToken(): void
    {
        $this->member('alice');
        $this->member('bob');

        $refused = $this->submit('alice', 'video/edit', ['video' => 'https://localhost/w/iWa2a6GGoZqnLinqgeaYR3', 'title' => 'x'], 'video/edit', 'video/edit/');
        $this->assertNotSame(302, $refused->status, 'an address of this machine is refused: no post');
        $this->assertSame('0', (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \IdnoPlugins\Video\Video::count();'));

        $noToken = $this->site()->request('POST', 'video/edit', ['Cookie' => $this->cookie('alice')], ['video' => 'https://youtu.be/dQw4w9WgXcQ']);
        $this->assertNotSame(200, $noToken->status);
        $this->assertSame('0', (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \IdnoPlugins\Video\Video::count();'));

        $made = $this->submit('alice', 'video/edit', ['video' => 'https://youtu.be/dQw4w9WgXcQ?t=5', 'title' => 'Mine'], 'video/edit', 'video/edit/');
        $this->assertSame(302, $made->status, $made->body);
        $id = (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \IdnoPlugins\Video\Video::getOne([])->getID();');
        $this->assertSame('dQw4w9WgXcQ', $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \Idno\Common\Entity::getByID(' . $this->literal($id) . ')->video_id;'));

        $this->assertNotSame(200, $this->get('video/edit/' . $id, 'bob')->status, 'another member is not given the form');
        $changed = $this->submit('bob', 'video/edit/' . $id, ['video' => 'https://vimeo.com/76979871', 'title' => 'Taken'], 'video/edit', 'video/edit/');
        $this->assertNotSame(302, $changed->status);
        $this->assertNotSame(302, $this->submit('bob', 'video/delete/' . $id, [], 'video/edit', 'video/edit/')->status);
        $this->assertSame('Mine', $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \Idno\Common\Entity::getByID(' . $this->literal($id) . ')->title;'));
        $this->assertSame(200, $this->get('video/edit/' . $id, 'alice')->status);

        $this->assertSame(302, $this->submit('alice', 'video/delete/' . $id, [], 'video/edit/' . $id, 'video/delete/' . $id)->status);
        $this->assertSame('0', (string) $this->runInSite('\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); return \IdnoPlugins\Video\Video::count();'));
    }

    // Catches: a member changing which services may be used, or the blocked list, on a site where they are not an administrator; and the settings not being kept.
    public function testOnlyAnAdministratorChangesTheVideoSettings(): void
    {
        $this->member('alice');
        $this->member('boss', true);

        $this->assertNotSame(200, $this->get('admin/video/', 'alice')->status);
        $this->assertSame(200, $this->get('admin/video/', 'boss')->status);

        $saved = $this->submit('boss', 'admin/video/', ['video_blocked_hosts' => "Bad.Example\nbad.example\nhttps://worse.example/x"], 'admin/video/', 'admin/video/');
        $this->assertSame(302, $saved->status, $saved->body);
        $this->assertTrue((bool) $this->runInSite('return \Idno\Core\Idno::container()->get(\IdnoPlugins\Video\Service\VideoSettings::class)->isBlockedHost("bad.example");'));
    }

    private const PEERTUBE = ['video_source' => 'link', 'video_url' => 'https://tube.example.org/w/iWa2a6GGoZqnLinqgeaYR3', 'video_provider' => 'peertube', 'video_id' => '913b145c-ab72-4bea-a2a0-6ee692616414', 'video_host' => 'tube.example.org'];

    // Catches: a blocked host, or every open service once an administrator turns them off, still being framed on a video that was posted before; and the
    // settings page saving but the draw ignoring it. A parent domain blocks its subdomains.
    public function testAnAdministratorsBlockedHostAndTurningOpenServicesOffTakeTheFrameAwayFromExistingVideos(): void
    {
        $this->member('boss', true);
        $video = $this->storedVideo('boss', 'On a PeerTube', self::PEERTUBE);
        $path = parse_url($video['url'], PHP_URL_PATH);

        $framed = $this->get($path);
        $this->assertStringContainsString('src="https://tube.example.org/videos/embed/913b145c-ab72-4bea-a2a0-6ee692616414"', $framed->body);
        $this->assertStringContainsString('sandbox=', $framed->body, 'a host anybody can run is sandboxed');

        $blocked = $this->submit('boss', 'admin/video/', ['video_open_services' => '1', 'video_blocked_hosts' => 'Example.ORG'], 'admin/video/', 'admin/video/');
        $this->assertSame(302, $blocked->status);
        $page = $this->get($path);
        $this->assertStringNotContainsString('<iframe', $page->body, 'the parent domain is blocked');
        $this->assertStringContainsString('Watch the video', $page->body, 'the address stays as a link');
        $this->assertStringContainsString('https://tube.example.org/w/iWa2a6GGoZqnLinqgeaYR3', $page->body);

        $this->submit('boss', 'admin/video/', ['video_open_services' => '1', 'video_blocked_hosts' => ''], 'admin/video/', 'admin/video/');
        $this->assertStringContainsString('<iframe', $this->get($path)->body, 'unblocked, it is framed again');

        $this->submit('boss', 'admin/video/', ['video_blocked_hosts' => ''], 'admin/video/', 'admin/video/');
        $this->assertStringNotContainsString('<iframe', $this->get($path)->body, 'open services are off');
        $this->assertStringContainsString('Watch the video', $this->get($path)->body);

        $youtube = $this->storedVideo('boss', 'On YouTube', self::YOUTUBE);
        $this->assertStringContainsString('<iframe', $this->get(parse_url($youtube['url'], PHP_URL_PATH))->body, 'the services with fixed hosts are not open services');
    }

    // Catches: a member's address on a blocked host, or any PeerTube or Loops address while open services are off, making the site ask that host; and the
    // same address being asked when nothing is blocked (so the test is not passing because nothing is ever asked).
    public function testNothingIsAskedOfABlockedHostOrWhenOpenServicesAreOff(): void
    {
        $this->member('alice');
        $result = $this->runInSite(
            '$c = \Idno\Core\Idno::container();'
            . ' $stub = new class { public int $asked = 0; public function resolve($candidate) { $this->asked++; return null; } };'
            . ' $c->set(\IdnoPlugins\Video\Service\OpenVideo::class, $stub);'
            . ' $settings = $c->get(\IdnoPlugins\Video\Service\VideoSettings::class);'
            . ' $try = function (bool $open, array $blocked, string $address) use ($settings, $stub) {'
            . '   $settings->save($open, $blocked); $before = $stub->asked; $v = new \IdnoPlugins\Video\Video();'
            . '   return [$v->setVideoAddress($address), $stub->asked - $before]; };'
            . ' $peertube = "https://tube.example.org/w/iWa2a6GGoZqnLinqgeaYR3"; $loops = "https://loops.school.example/v/gm_hz4W_iG";'
            . ' return ['
            . '   "control" => $try(true, [], $peertube),'
            . '   "blocked" => $try(true, ["example.org"], $peertube),'
            . '   "blocked loops" => $try(true, ["loops.school.example"], $loops),'
            . '   "off" => $try(false, [], $peertube),'
            . '   "off loops" => $try(false, [], $loops),'
            . '   "youtube off" => $try(false, [], "https://youtu.be/dQw4w9WgXcQ"),'
            . ' ];'
        );

        $this->assertSame([false, 1], $result['control'], 'an allowed host is asked once');
        $this->assertSame([false, 0], $result['blocked']);
        $this->assertSame([false, 0], $result['blocked loops']);
        $this->assertSame([false, 0], $result['off']);
        $this->assertSame([false, 0], $result['off loops']);
        $this->assertSame([true, 0], $result['youtube off'], 'a service with fixed hosts is still accepted, and never asked');
    }

    // Catches: a hostile or tampered video record putting script, a frame or a javascript: address into what other servers and feed readers are given
    // (ActivityPub, RSS, JSON), and a good record's output losing its link or growing a player.
    public function testFeedJsonAndFederatedOutputCarryTheLinkAndNeverAPlayerOrMarkupFromARecord(): void
    {
        $this->member('alice');
        $good = $this->storedVideo('alice', 'A good one', self::YOUTUBE);
        $hostile = $this->storedVideo('alice', '<script>alert(1)</script>Hostile', [
            'video_source' => 'link', 'video_url' => 'javascript:alert(1)', 'video_provider' => 'youtube', 'video_id' => 'x" onload="alert(1)',
            'body' => '<script>alert(2)</script><p onclick="alert(3)">Words</p>',
        ]);
        $badHost = $this->storedVideo('alice', 'Bad host', ['video_source' => 'link', 'video_url' => 'https://evil.example/"><iframe src=//evil.example>', 'video_provider' => 'peertube', 'video_id' => 'abc', 'video_host' => '127.0.0.1']);

        foreach (['?_t=rss', '?_t=json'] as $suffix) {
            $feed = $this->get('content/all/' . $suffix)->body;
            $this->assertStringContainsString('https://www.youtube.com/watch?v=dQw4w9WgXcQ', str_replace(['\\/', '&amp;'], ['/', '&'], $feed), 'the link to the video is in ' . $suffix);
            $this->assertStringNotContainsString('youtube-nocookie', $feed, 'no player in ' . $suffix);
            foreach (['javascript:', '<script', '<iframe', 'onclick=', 'onload='] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, str_replace(['\\u003C', '\\u003c'], '<', $feed), $forbidden . ' is not in ' . $suffix);
            }
        }

        $objects = $this->runInSite(
            '$out = []; foreach (json_decode(' . $this->literal((string) json_encode([$good['id'], $hostile['id'], $badHost['id']])) . ', true) as $id) {'
            . ' $out[] = \IdnoPlugins\ActivityPub\ActivityBuilder::buildObject(\Idno\Common\Entity::getByID($id)); } return $out;'
        );
        $this->assertSame('Note', $objects[0]['type']);
        $this->assertStringContainsString('<a href="https://www.youtube.com/watch?v=dQw4w9WgXcQ&amp;t=30">', $objects[0]['content'], 'the federated post links the video');
        $this->assertStringNotContainsString('<iframe', $objects[0]['content']);
        foreach ([$objects[1], $objects[2]] as $object) {
            $content = (string) json_encode($object);
            foreach (['javascript:', '<script', '<iframe', 'onclick', 'onload'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, str_replace(['\\u003C', '\\u003c'], '<', $content), $forbidden . ' is not federated');
            }
        }
    }

    // Catches: a video record stored as Idno 1.9 left it (its document converted by the upgrade's reference conversion: public ids replaced by record ids,
    // the class name as its subtype) not being listed or drawn by the plugin, or being drawn with markup from its fields.
    public function testAVideoRecordTheUpgradeConvertedIsListedAndDrawn(): void
    {
        $this->member('alice');
        $stored = $this->runInSite(
            '\Idno\Core\Idno::site()->db()->setIgnoreAccess(true); $alice = \Idno\Entities\User::getByHandle("alice");'
            . ' $members = \Idno\Upgrade\References\MemberDirectory::of([["id" => $alice->getID(), "handle" => "alice", "created" => (int) $alice->created, "uuid" => $alice->publicId()]]);'
            . ' $map = \Idno\Upgrade\References\ReferenceMap::of([$alice->publicId() => ["id" => $alice->getID(), "type" => "user"]], $members);'
            . ' $addresses = \Idno\Core\Idno::container()->get(\Idno\Legacy\LegacyIdentityAddresses::class)->current();'
            . ' $document = ["entity_subtype" => "IdnoPlugins\\Video\\Video", "owner" => $alice->publicId(), "access" => "PUBLIC", "title" => "An old holiday film", "body" => "<p>From 1.9</p>",'
            . '   "slug" => "an-old-holiday-film", "publish_status" => "published", "created" => 1500000000, "updated" => 1500000000,'
            . '   "video_source" => "link", "video_url" => "https://vimeo.com/76979871/0a1b2c3d4e", "video_provider" => "vimeo", "video_id" => "76979871", "video_key" => "0a1b2c3d4e", "video_start" => 0];'
            . ' $converted = \Idno\Upgrade\References\DocumentReferences::convert($document, $map, $addresses)->document;'
            . ' if ($converted["owner"] !== $alice->getID()) { return ["owner not converted"]; }'
            . ' $v = new \IdnoPlugins\Video\Video();'
            . ' foreach ($converted as $field => $value) { if ($field !== "entity_subtype") { $v->$field = $value; } }'
            . ' $v->save(true); return ["id" => $v->getID(), "url" => $v->getURL(), "found" => (bool) \IdnoPlugins\Video\Video::getByID($v->getID())];'
        );
        $this->assertSame(true, $stored['found'] ?? null, json_encode($stored));

        $page = $this->get(parse_url((string) $stored['url'], PHP_URL_PATH));
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('src="https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&amp;dnt=1"', $page->body);
        $this->assertStringContainsString('An old holiday film', $page->body);
        $this->assertStringContainsString('From 1.9', $page->body);
        $this->assertStringContainsString('An old holiday film', $this->get('content/all/')->body, 'the stream lists it');
    }
}
