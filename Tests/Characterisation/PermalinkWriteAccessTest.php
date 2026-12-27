<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * Who may write to a post through its permalink, and what happens before that is known: a visitor with the token of their own session and a member
 * who does not own the post change nothing, store no file and make the site fetch no address; the owner's request still works. Each test starts a
 * site of its own, because the requests change it.
 */
final class PermalinkWriteAccessTest extends PermalinkSiteCase
{
    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** The number of files in the site's upload directory, not counting `.htaccess` and `readme.txt`. */
    private function filesStored(): int
    {
        $count = 0;
        $directory = $this->uploadDirectory();
        if (!is_dir($directory)) {
            return 0;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getFilename() !== '.htaccess' && $file->getFilename() !== 'readme.txt') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * A multipart body.
     *
     * @param array<string, string>                                 $fields Form fields, by name.
     * @param array<string, array{string, string, string}>          $files  field => [file name, type, bytes]
     *
     * @return array{string, string} the content type header and the body
     */
    private static function multipart(array $fields, array $files = []): array
    {
        $boundary = 'b' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        foreach ($files as $name => [$file, $type, $bytes]) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"; filename=\"$file\"\r\nContent-Type: $type\r\n\r\n$bytes\r\n";
        }

        return ['multipart/form-data; boundary=' . $boundary, $body . "--$boundary--\r\n"];
    }

    /**
     * The ways a requester who does not own the post can write to it: a visitor with the token of the session they were given, and another member.
     *
     * @return array<string, array<string, string>> kind => headers, with the token's value under `token`
     */
    private function nonOwners(): array
    {
        $cookie = self::sessionCookie($this->site()->request('GET', '/'));

        return [
            'visitor' => ['Cookie' => $cookie, 'token' => $this->tokenWith(['Cookie' => $cookie])],
            'member' => $this->asViewer('member') + ['token' => $this->tokenOf('member')],
        ];
    }

    /**
     * Builds the headers and multipart body of a form post as one of the kinds of caller, with that caller's form token added.
     *
     * @param array<string, string> $who The caller's request headers, plus its form token under `token`.
     *
     * @return array{array<string, string>, string} The request headers (the caller's, with the multipart content type) and the body.
     */
    private function asWriter(array $who, array $fields, array $files = []): array
    {
        $token = $who['token'];
        unset($who['token']);
        [$type, $body] = self::multipart($fields + ['__bTk' => $token], $files);

        return [$who + ['Content-Type' => $type], $body];
    }

    /** What the sink of this name recorded (the requests sent to it), as a list of requests. */
    private function sinkRequests(string $name): array
    {
        return $this->site()->request('GET', '_test/sink/' . $name . '/log')->json();
    }

    /** The body text of the entity with this id, read inside the site. */
    private function bodyOf(string $id): string
    {
        return (string) $this->runInSite('return (string) (\Idno\Common\Entity::getByID(' . $this->literal($id) . ')->body ?? \'\');');
    }

    public function testAVisitorAndAnotherMemberStoreNoFileThroughAPhotoOrMediaPermalink(): void
    {
        $paths = $this->seedPermalinkContent();
        $before = $this->filesStored();
        $targets = [
            ['/' . $paths['photo'], ['photo' => ['x.png', 'image/png', base64_decode(self::PNG)]]],
            ['/' . $paths['media'], ['media' => ['x.mp3', 'audio/mpeg', 'not really audio bytes']]],
        ];
        foreach ($targets as [$path, $files]) {
            foreach ($this->nonOwners() as $kind => $who) {
                [$headers, $body] = $this->asWriter($who, ['title' => 'Changed', 'body' => 'Changed by ' . $kind], $files);
                $answer = $this->site()->request('POST', $path, $headers, $body);
                $this->assertGreaterThanOrEqual(300, $answer->status, "$kind $path");
                $this->assertSame($before, $this->filesStored(), "$kind $path: no file was stored");
            }
        }
        $this->assertStringNotContainsString('Changed', $this->bodyOf((string) $paths['ids']['photo']));
    }

    public function testAVisitorAndAnotherMemberMakeTheSiteFetchNothingThroughAPermalink(): void
    {
        $paths = $this->seedPermalinkContent();
        $sink = 'permalink-write-' . bin2hex(random_bytes(4));
        $address = $this->baseUrl() . '_test/sink/' . $sink;
        $before = [];
        $targets = [
            'note' => ['/' . $paths['status'], ['body' => 'Changed', 'inreplyto' => $address]],
            'article' => ['/' . $paths['article'], ['body' => '<p>Changed</p>', 'title' => 'Changed', 'inreplyto' => $address]],
            'bookmark' => ['/' . $paths['bookmark'], ['bookmark-of' => $address, 'description' => 'Changed']],
        ];
        foreach ($targets as $what => [$path, $fields]) {
            foreach ($this->nonOwners() as $kind => $who) {
                [$headers, $body] = $this->asWriter($who, $fields);
                $this->site()->request('POST', $path, $headers, $body);
                $this->assertStringNotContainsString('Changed', $this->bodyOf((string) $paths['ids'][$what === 'note' ? 'status' : $what]), "$kind $what is unchanged");
            }
        }
        $this->assertSame([], $this->sinkRequests($sink), 'the site fetched nothing for a requester who may not edit');
    }

    /**
     * A script's (XHR) POST or DELETE of a member to a post they may not read is answered as one to a post that is not there is: the same status, headers
     * that say the same and an empty body, and the post is neither changed nor deleted.
     */
    public function testAScriptsWriteToAHiddenPostIsAnsweredAsOneToAMissingPost(): void
    {
        $paths = $this->seedPermalinkContent();
        $hidden = '/' . $paths['bob-owner'];
        $missing = '/2026/no-such-slug-here';
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        $id = '00000000000040008000000000000043';
        foreach (['POST', 'DELETE'] as $method) {
            $answers = [];
            foreach (['hidden' => $hidden, 'missing' => $missing] as $kind => $path) {
                $token = $this->tokenOf('member');
                if ($method === 'POST') {
                    $answers[$kind] = $this->site()->request('POST', $path, $this->asViewer('member', $xhr), ['__bTk' => $token, 'body' => 'Changed by a script']);
                } else {
                    $answers[$kind] = $this->site()->request('DELETE', $path . '?__bTk=' . $token, $this->asViewer('member', $xhr));
                }
            }
            $this->assertSame($answers['missing']->status, $answers['hidden']->status, $method . ': the status');
            $this->assertSame($answers['missing']->body, $answers['hidden']->body, $method . ': the body');
            $this->assertSame('', $answers['hidden']->body, $method);
            $this->assertSame($answers['missing']->header('Content-Type'), $answers['hidden']->header('Content-Type'), $method . ': the type');
        }
        $record = $this->runInSite('return \\Idno\\Core\\Idno::container()->get(\\Idno\\Storage\\RecordStore::class)->findById(\'entities\', ' . $this->literal($id) . ');');
        $this->assertIsArray($record, 'the post is still stored');
        $this->assertStringNotContainsString('Changed by a script', (string) ($record['body'] ?? ''));
    }

    public function testTheOwnerStillEditsAPostAndStoresAFileThroughItsPermalink(): void
    {
        $paths = $this->seedPermalinkContent();
        $before = $this->filesStored();
        $token = $this->tokenOf('admin');
        [$type, $body] = self::multipart(['__bTk' => $token, 'title' => 'A fixture photo', 'body' => 'Edited by the owner'], ['photo' => ['x.png', 'image/png', base64_decode(self::PNG)]]);
        $answer = $this->site()->request('POST', '/' . $paths['photo'], $this->asViewer('admin', ['Content-Type' => $type]), $body);
        $this->assertLessThan(400, $answer->status);
        $this->assertGreaterThan($before, $this->filesStored(), 'the owner stored the file');
        $this->assertStringContainsString('Edited by the owner', $this->bodyOf((string) $paths['ids']['photo']));
        [$type, $body] = self::multipart(['__bTk' => $this->tokenOf('admin'), 'body' => 'A note edited by the owner']);
        $this->site()->request('POST', '/' . $paths['status'], $this->asViewer('admin', ['Content-Type' => $type]), $body);
        $this->assertSame('A note edited by the owner', $this->bodyOf((string) $paths['ids']['status']));
    }

    public function testAnotherMembersRequestToAnEditAddressStoresAndFetchesNothing(): void
    {
        $paths = $this->seedPermalinkContent();
        $ids = $paths['ids'];
        $sink = 'edit-write-' . bin2hex(random_bytes(4));
        $address = $this->baseUrl() . '_test/sink/' . $sink;
        $before = $this->filesStored();
        $member = $this->asViewer('member') + ['token' => $this->tokenOf('member')];
        $requests = [
            ['/photo/edit/' . $ids['photo'], ['title' => 'Changed', 'body' => 'Changed'], ['photo' => ['x.png', 'image/png', base64_decode(self::PNG)]]],
            ['/media/edit/' . $ids['media'], ['title' => 'Changed', 'body' => 'Changed'], ['media' => ['x.mp3', 'audio/mpeg', 'not really audio bytes']]],
            ['/status/edit/' . $ids['status'], ['body' => 'Changed', 'inreplyto' => $address], []],
            ['/entry/edit/' . $ids['article'], ['body' => '<p>Changed</p>', 'title' => 'Changed', 'inreplyto' => $address], []],
            ['/like/edit/' . $ids['bookmark'], ['bookmark-of' => $address, 'description' => 'Changed'], []],
            ['/checkin/edit/' . $ids['checkin'], ['lat' => '10', 'long' => '20', 'placename' => 'Changed', 'body' => 'Changed'], []],
            ['/event/edit/' . $ids['event'], ['title' => 'Changed', 'body' => 'Changed', 'inreplyto' => $address], []],
            ['/rsvp/edit/' . $ids['rsvp'], ['rsvp' => 'no', 'body' => 'Changed', 'inreplyto' => $address], []],
        ];
        foreach ($requests as [$path, $fields, $files]) {
            [$headers, $body] = $this->asWriter($member, $fields, $files);
            $answer = $this->site()->request('POST', $path, $headers, $body);
            $this->assertSame(403, $answer->status, $path);
        }
        $this->assertSame($before, $this->filesStored(), 'no file was stored');
        $this->assertSame([], $this->sinkRequests($sink), 'nothing was fetched');
    }

    // A member the site lets read and not write cannot delete their own post, or take a file off it, at any of the addresses that delete (the generic one,
    // the permalink's DELETE, the file's), as they cannot at the content type's; and none of them tells them whether an id names a post
    public function testAReadOnlyMemberDeletesNothingTheyOwnAnywhere(): void
    {
        $this->seedPermalinkContent();
        $this->seedReadOnlyMember();
        $made = $this->runInSite(<<<'PHP'
        $dora = \Idno\Entities\User::getByHandle('dora');
        $path = tempnam(sys_get_temp_dir(), 'idno-ro-');
        file_put_contents($path, str_repeat('attached ', 40));
        $file = \Idno\Entities\File::createFromFile($path, 'a.txt', 'text/plain', true);
        unlink($path);
        $posts = [];
        foreach (['generic', 'permalink', 'attachment', 'type'] as $name) {
            $post = new \IdnoPlugins\Status\Status();
            $post->body = 'Dora wrote ' . $name;
            $post->setOwner($dora);
            $post->setAccess('PUBLIC');
            if ($name === 'attachment') {
                $post->attachFile($file);
            }
            $post->save(true);
            $posts[$name] = [$post->getID(), substr($post->getURL(), strlen(\Idno\Core\Idno::site()->config()->getURL()))];
        }
        return $posts + ['file' => (string) $file->file['_id']];
        PHP);
        $dora = $this->asViewer('readonly');
        $token = $this->tokenOf('readonly');
        $referer = ['Referer' => $this->baseUrl()];

        $answers = [
            'generic' => $this->site()->request('POST', '/delete/' . $made['generic'][0], $dora, ['__bTk' => $token]),
            'permalink' => $this->site()->request('DELETE', '/' . $made['permalink'][1] . '?__bTk=' . $token, $dora + $referer),
            'attachment' => $this->site()->request('POST', '/attachment/' . $made['attachment'][0] . '/' . $made['file'], $dora, ['__bTk' => $token]),
            'type' => $this->site()->request('POST', '/status/delete/' . $made['type'][0], $dora, ['__bTk' => $token]),
        ];
        // the permission is asked before anything about the post is looked up, so an id that names no post is refused as a real one is
        $missing = [
            'generic of a missing post' => $this->site()->request('POST', '/delete/0000000000004000800000000000fff2', $dora, ['__bTk' => $token]),
            'attachment of a missing post' => $this->site()->request('POST', '/attachment/0000000000004000800000000000fff2/' . $made['file'], $dora, ['__bTk' => $token]),
        ];
        foreach ($missing as $name => $answer) {
            $this->assertSame(403, $answer->status, $name);
        }
        foreach ($answers as $name => $answer) {
            $this->assertSame(403, $answer->status, $name);
            $this->assertSame('1', (string) $this->runInSite('return \\Idno\\Common\\Entity::getByID(' . $this->literal((string) $made[$name][0]) . ') ? "1" : "0";'), $name . ': the post is still there');
        }
        $this->assertSame(1, (int) $this->runInSite('return count(\\Idno\\Common\\Entity::getByID(' . $this->literal((string) $made['attachment'][0]) . ')->getAttachments());'), 'and the file is still on the post');
    }

    public function testARedirectAfterAWriteOrADeleteStaysOnTheSite(): void
    {
        $paths = $this->seedPermalinkContent();
        $ids = $paths['ids'];
        $evil = 'https://evil.example/landing';
        $same = fn (SiteResponse $answer): bool => str_starts_with($answer->lines('location')[0] ?? '', $this->baseUrl());
        // the edit form's `forward-to` field
        $answer = $this->site()->request('POST', '/status/edit/' . $ids['status'], $this->asViewer('admin'), ['__bTk' => $this->tokenOf('admin'), 'body' => 'Edited', 'forward-to' => $evil]);
        $this->assertSame(302, $answer->status);
        $this->assertTrue($same($answer), 'forward-to: ' . ($answer->lines('location')[0] ?? ''));
        // the `Referer` of a delete
        foreach (['/delete/' . $ids['status'], '/photo/delete/' . $ids['photo']] as $path) {
            $answer = $this->site()->request('POST', $path, $this->asViewer('admin', ['Referer' => $evil]), ['__bTk' => $this->tokenOf('admin')]);
            $this->assertSame(302, $answer->status, $path);
            $this->assertTrue($same($answer), $path . ': ' . ($answer->lines('location')[0] ?? ''));
        }
    }

    public function testTheStaticPagesCategoryPagesAreForAnAdministrator(): void
    {
        $this->seedPermalinkContent();
        foreach (['add' => ['category' => 'Mine'], 'edit' => ['category' => 'Mine', 'new_category' => 'Yours'], 'delete' => ['category' => 'Mine']] as $page => $fields) {
            foreach ($this->nonOwners() as $kind => $who) {
                $token = $who['token'];
                unset($who['token']);
                $answer = $this->site()->request('POST', '/admin/staticpages/' . $page . '/', $who, $fields + ['__bTk' => $token]);
                $this->assertSame(403, $answer->status, "$kind $page");
            }
            $answer = $this->site()->request('POST', '/admin/staticpages/' . $page . '/', $this->asViewer('admin'), $fields + ['__bTk' => $this->tokenOf('admin')]);
            $this->assertSame(302, $answer->status, "an administrator $page");
        }
    }

    /** @return list<string> the static pages categories, in order, as the site stored them */
    private function staticPagesCategories(): array
    {
        return $this->runInSite('return \Idno\Core\Idno::site()->plugins()->get(\'StaticPages\')->getCategories();');
    }

    /**
     * Another site that makes an administrator's browser POST to the reorder addresses reorders the menu unless the form token is asked for: a request
     * with no token changes nothing, the administrator's own request with the token does.
     */
    public function testReorderingStaticPagesNeedsTheAdministratorsFormToken(): void
    {
        $this->seedPermalinkContent();
        $token = $this->tokenOf('admin');
        foreach (['A', 'B'] as $category) {
            $saved = $this->site()->request('POST', '/admin/staticpages/add/', $this->asViewer('admin'), ['category' => $category, '__bTk' => $token]);
            $this->assertSame(302, $saved->status);
        }
        $this->assertSame(['A', 'B'], $this->staticPagesCategories());

        $answer = $this->site()->request('POST', '/admin/staticpages/reorder/', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']), ['category' => 'B', 'position' => '0']);
        $this->assertNotSame(202, $answer->status, 'no token, no reorder');
        $this->assertSame(['A', 'B'], $this->staticPagesCategories());

        $answer = $this->site()->request('POST', '/admin/staticpages/reorder/', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']), ['category' => 'B', 'position' => '0', '__bTk' => $token]);
        $this->assertSame(202, $answer->status);
        $this->assertSame(['B', 'A'], $this->staticPagesCategories());
    }

    /** The same rule for ordering the pages inside a category: with no token the page is not found, moved or saved. */
    public function testReorderingAStaticPageNeedsTheAdministratorsFormToken(): void
    {
        $this->seedPermalinkContent();
        $token = $this->tokenOf('admin');
        $ids = $this->runInSite('$ids = []; foreach (["First" => 10, "Second" => 5] as $title => $priority) { $p = new \IdnoPlugins\StaticPages\StaticPage(); $p->title = $title; $p->body = "x"; $p->category = "A"; $p->priority = $priority; $p->setAccess("PUBLIC"); $p->save(true); $ids[] = $p->getID(); } return $ids;');
        $order = fn (): array => $this->runInSite('$out = []; foreach (\Idno\Core\Idno::site()->plugins()->get(\'StaticPages\')->getPagesByCategory("A") as $p) { $out[] = $p->title; } return $out;');
        $before = $order();
        $this->assertSame(['First', 'Second'], $before);

        $answer = $this->site()->request('POST', '/admin/staticpages/reorder/page', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']), ['page' => $ids[1], 'position' => '0']);
        $this->assertNotSame(202, $answer->status, 'no token, no reorder');
        $this->assertSame($before, $order());

        $answer = $this->site()->request('POST', '/admin/staticpages/reorder/page', $this->asViewer('admin', ['X-Requested-With' => 'XMLHttpRequest']), ['page' => $ids[1], 'position' => '0', '__bTk' => $token]);
        $this->assertSame(202, $answer->status);
        $this->assertSame(['Second', 'First'], $order());
    }

    /**
     * The form's title lookup is a GET and stays one (it only reads an address the member typed); a POST to it looks nothing up, with the form token or
     * without it (it is the site's 404 page), so another site cannot make a member's browser ask the site to fetch an address.
     */
    public function testTheBookmarkTitleLookupIsAGetOnly(): void
    {
        $this->seedPermalinkContent();
        $sink = 'title-lookup-' . bin2hex(random_bytes(4));
        $address = $this->baseUrl() . '_test/sink/' . $sink;

        $this->site()->request('POST', '/like/callback/', $this->asViewer('member'), ['url' => $address]);
        $this->assertSame([], $this->sinkRequests($sink), 'a POST with no token makes the site fetch nothing');
        $answer = $this->site()->request('POST', '/like/callback/', $this->asViewer('member'), ['url' => $address, '__bTk' => $this->tokenOf('member')]);
        $this->assertSame(404, $answer->status, 'a POST with the token is not a lookup either: the lookup takes no POST');
        $this->assertSame([], $this->sinkRequests($sink), 'and fetches nothing');

        $answer = $this->site()->request('GET', '/like/callback/?url=' . rawurlencode($address), $this->asViewer('member'));
        $this->assertSame(200, $answer->status);
        $this->assertArrayHasKey('value', $answer->json());
        $this->assertCount(1, $this->sinkRequests($sink), 'the form\'s GET still looks the address up');
    }

    // Catches: a HEAD of the bookmark form (which draws nothing) making the site fetch the address in its query, so any client could have it fetch pages
    public function testAHeadOfTheBookmarkFormFetchesNothingAndItsGetFetchesOnce(): void
    {
        $this->seedPermalinkContent();
        $sink = 'bookmark-form-' . bin2hex(random_bytes(4));
        $address = $this->baseUrl() . '_test/sink/' . $sink;

        $this->site()->request('HEAD', '/like/edit?url=' . rawurlencode($address), $this->asViewer('member'));
        $this->assertSame([], $this->sinkRequests($sink), 'a HEAD looks nothing up');

        $answer = $this->site()->request('GET', '/like/edit?url=' . rawurlencode($address), $this->asViewer('member'));
        $this->assertSame(200, $answer->status);
        $this->assertCount(1, $this->sinkRequests($sink), 'the form\'s GET looks the address up once');
    }

    /**
     * A HEAD of the profile's edit address is answered as its GET is, without the form: the owner is told the form is there, another member is refused.
     * Catches: a HEAD that is not served by the page, or that hands the form's headers to someone who may not have it.
     */
    public function testAHeadOfTheProfileEditAddressIsAnsweredAsItsGetIs(): void
    {
        $this->seedPermalinkContent();
        $path = '/profile/' . self::MEMBER . '/edit/';
        foreach (['owner' => 200, 'member' => 403, 'visitor' => 403] as $viewer => $status) {
            $get = $this->site()->request('GET', $path, $this->asViewer($viewer));
            $head = $this->site()->request('HEAD', $path, $this->asViewer($viewer));
            $this->assertSame($status, $get->status, "$viewer GET");
            $this->assertSame($get->status, $head->status, "$viewer HEAD");
            $this->assertSame('', $head->body, "$viewer HEAD has no body");
        }
    }

    /**
     * The edit form of an account that is being deleted is offered to nobody: a visitor is sent home as for a handle nobody has (the account is not
     * said to exist) and an administrator, who can find it, is refused.
     */
    public function testTheEditFormOfAnAccountBeingDeletedIsOfferedToNobody(): void
    {
        $this->seedPermalinkContent();
        $this->asViewer('admin');
        $this->runInSite('return \Idno\Entities\User::getByHandle(' . $this->literal(self::MEMBER_OTHER) . ')->close();');
        $path = '/profile/' . self::MEMBER_OTHER . '/edit/';

        $visitor = $this->site()->request('GET', $path);
        $this->assertSame(302, $visitor->status);
        $this->assertSame(403, $this->site()->request('GET', $path, $this->asViewer('admin'))->status);
    }
}
