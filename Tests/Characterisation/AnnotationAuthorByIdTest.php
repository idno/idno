<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The author of a comment a site made itself is the member the comment records by id, so the right to edit and delete it does not depend on any address:
 * it holds as the site is served at another address, and no remote page can claim it by naming a profile address. Each test starts a site of its own.
 */
final class AnnotationAuthorByIdTest extends PermalinkSiteCase
{
    private const NOTE_ID = '0000000000004000800000000000006b';

    /** Seeds, on Bob's annotated note: Carol's and Ada's comments and Carol's like as the site stores them now (a bare key and the member's id), and a webmention that claims Carol's profile. */
    private function seed(): string
    {
        $paths = $this->seedPermalinkContent();
        $code = <<<'PHP'
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $record = $store->findById('entities', '0000000000004000800000000000006b');
        $carol = \Idno\Entities\User::getByHandle('carol');
        $ada = \Idno\Entities\User::getByHandle('ada');
        $made = static fn (string $ownerId, string $content): array => ['permalink' => '', 'owner_name' => 'Someone', 'owner_id' => $ownerId, 'content' => $content, 'time' => (int) strtotime('2026-02-12 10:00:00 UTC'), 'title' => '', 'made_here' => true];
        $record['annotations'] = ['reply' => [], 'like' => [], 'mention' => []];
        $record['annotations']['like'][md5('carol-like')] = $made((string) $carol->getID(), '');
        $record['annotations']['reply'][md5('carol-reply')] = $made((string) $carol->getID(), 'Carol wrote this herself.');
        $record['annotations']['reply'][md5('ada-reply')] = $made((string) $ada->getID(), 'Ada wrote this herself.');
        $record['annotations']['reply'][md5('claim')] = ['permalink' => 'https://remote.example/post', 'owner_name' => 'Someone', 'owner_url' => $carol->getURL(), 'owner_image' => '', 'content' => 'A remote page that says Carol wrote it.', 'time' => (int) strtotime('2026-02-12 10:00:00 UTC'), 'title' => '', 'made_here' => false];
        $store->save('entities', $record);

        return true;
        PHP;
        $this->assertTrue($this->runInSite($code));

        return '/' . $paths['bob-annotated'];
    }

    /** Posts the deletion of one seeded annotation (named by the text its key was made from) as the given viewer, with the viewer's form token. */
    private function removeAs(string $viewer, string $note, string $name, array $headers = []): SiteResponse
    {
        return $this->site()->request('POST', $note . '/annotations/' . md5($name) . '/delete', $this->asViewer($viewer, $headers), ['__bTk' => $this->tokenOf($viewer)]);
    }

    /** Fetches the annotations list of a note as the given viewer and returns its body. */
    private function listBody(string $note, string $viewer = 'visitor'): string
    {
        return $this->site()->request('GET', $note . '/annotations/', $this->asViewer($viewer))->body;
    }

    /** Catches: a member who cannot delete their own comment (or anyone's) once the site is served at another address, or a webmention that names a profile that deletes. */
    public function testTheAuthorByIdDeletesTheirOwnAndNothingElse(): void
    {
        $note = $this->seed();
        $this->assertStringContainsString('Carol wrote this herself.', $this->listBody($note));
        $this->assertSame(2, substr_count($this->listBody($note, 'member'), '>Delete</a>'), 'Carol sees the link on her like and her reply only');

        $this->removeAs('member', $note, 'ada-reply');
        $this->assertStringContainsString('Ada wrote this herself.', $this->listBody($note), 'another member\'s comment stays');
        $this->removeAs('member', $note, 'claim');
        $this->assertStringContainsString('A remote page that says Carol wrote it.', $this->listBody($note), 'a webmention that names her profile is not hers');

        $cookie = self::sessionCookie($this->site()->request('GET', '/'));
        $visitor = $this->site()->request('POST', $note . '/annotations/' . md5('carol-reply') . '/delete', ['Cookie' => $cookie], ['__bTk' => $this->tokenWith(['Cookie' => $cookie])]);
        $this->assertSame(403, $visitor->status);
        $this->assertStringContainsString('Carol wrote this herself.', $this->listBody($note), 'a visitor deletes nothing');

        $this->assertSame(302, $this->removeAs('member', $note, 'carol-reply')->status);
        $this->assertStringNotContainsString('Carol wrote this herself.', $this->listBody($note), 'her own reply is gone');
        $this->assertStringContainsString('Ada wrote this herself.', $this->listBody($note));
    }

    /** Catches: a comment that the owner of the post cannot take down, or a remote comment that a member can. */
    public function testThePostsOwnerAndAnAdministratorRemoveACommentAndAMemberRemovesNoRemoteOne(): void
    {
        $note = $this->seed();
        $this->removeAs('owner', $note, 'claim');
        $this->assertStringNotContainsString('A remote page that says Carol wrote it.', $this->listBody($note));
        $this->removeAs('admin', $note, 'ada-reply');
        $this->assertStringNotContainsString('Ada wrote this herself.', $this->listBody($note));
    }
}
