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
}
