<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A post a member may not READ is the page of a post that is not there at its form and its save, whether or not they could edit it: not a 403 or a form,
 * which would tell them the post exists, and nothing is stored. The site is the permalink's (Bob's post that is private to him, a stranger asking for it:
 * Carol).
 */
final class ContentFormReadAccessTest extends PermalinkSiteCase
{
    /** This class asserts its answers itself and records none (the site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException('ContentFormReadAccessTest records no answer.');
    }

    // Catches: another member given the form of (or a refusal about) a private post of Bob's, which tells them it exists
    public function testAMemberAtTheFormOfAPrivatePostOfAnotherMemberGetsTheMissingPageAndStoresNothing(): void
    {
        $this->seedPermalinkContent();
        $id = $this->runInSite('$bob = \Idno\Entities\User::getByHandle("bob"); $found = [];'
            . ' foreach (\Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->find("entities", \Idno\Storage\Criteria::fromLegacyArray(["owner" => $bob->getUUID()]), 1000, 0) as $r) {'
        . ' if (($r["access"] ?? "") === $bob->getUUID() && str_ends_with((string) ($r["entity_subtype"] ?? ""), "Status")) { $found[] = $r["_id"]; } } return $found[0] ?? null;');
        $this->assertIsString($id, 'the site has a note private to Bob');
        $before = $this->entitiesFingerprint();

        $get = $this->site()->request('GET', '/status/edit/' . $id, $this->asViewer('member'));
        $this->assertSame(404, $get->status);
        $this->assertStringNotContainsString('name="body"', $get->body);

        $post = $this->site()->request('POST', '/status/edit/' . $id, $this->asViewer('member'), ['__bTk' => $this->tokenOf('member'), 'body' => 'Carol takes it over', 'access' => 'PUBLIC']);
        $this->assertSame(404, $post->status);
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing was stored');

        $owner = $this->site()->request('GET', '/status/edit/' . $id, $this->asViewer('owner'));
        $this->assertSame(200, $owner->status, 'the post\'s own owner still has its form');
    }

    /** The id of a note private to Bob, which only he may read. */
    private function privateNote(): string
    {
        $id = $this->runInSite('$bob = \Idno\Entities\User::getByHandle("bob"); $found = [];'
            . ' foreach (\Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->find("entities", \Idno\Storage\Criteria::fromLegacyArray(["owner" => $bob->getUUID()]), 1000, 0) as $r) {'
        . ' if (($r["access"] ?? "") === $bob->getUUID() && str_ends_with((string) ($r["entity_subtype"] ?? ""), "Status")) { $found[] = $r["_id"]; } } return $found[0] ?? null;');
        $this->assertIsString($id, 'the site has a note private to Bob');

        return $id;
    }

    // Catches: the pages that act on any post by its id telling another member a private post exists (the edit page sent them to the post, the file removal answered 403)
    // or acting on it (a delete, a file removed)
    public function testTheEditDeleteAndFileAddressesOfAPrivatePostOfAnotherMemberAnswerAsOneThatIsNotThere(): void
    {
        $this->seedPermalinkContent();
        $id = $this->privateNote();
        $before = $this->entitiesFingerprint();

        $edit = $this->site()->request('GET', '/edit/' . $id, $this->asViewer('member'));
        $this->assertSame(302, $edit->status);
        $this->assertSame($this->baseUrl(), $edit->header('Location'), 'home, not the post\'s own address, which would say it is there');

        $delete = $this->site()->request('POST', '/delete/' . $id, $this->asViewer('member'), ['__bTk' => $this->tokenOf('member')]);
        $this->assertSame(302, $delete->status);
        $this->assertSame($this->baseUrl(), $delete->header('Location'));

        $file = $this->site()->request('POST', '/attachment/' . $id . '/00000000000040008000000000000013/', $this->asViewer('member'), ['__bTk' => $this->tokenOf('member')]);
        $this->assertSame(410, $file->status, 'the missing page, not a 403');
        $this->assertSame($before, $this->entitiesFingerprint(), 'nothing was changed or deleted');
    }

    // Catches: a removal naming a file the post does not hold still saving the post (the legacy page saved it whatever the id, firing `updated` and federation)
    public function testNamingAFileThePostDoesNotHoldSavesNothing(): void
    {
        $paths = $this->seedPermalinkContent();
        $this->assertNotEmpty($paths);
        $note = '00000000000040008000000000000041';
        $photo = '00000000000040008000000000000063';
        $file = '00000000000040008000000000000013';
        $before = $this->entitiesFingerprint();

        $answer = $this->site()->request('POST', '/attachment/' . $note . '/' . $file . '/', $this->asViewer('owner'), ['__bTk' => $this->tokenOf('owner')]);

        $this->assertSame(302, $answer->status);
        $this->assertSame($before, $this->entitiesFingerprint(), 'neither post was saved');
        $stored = $this->runInSite('$photo = \Idno\Common\Entity::getByID("' . $photo . '"); return array_column($photo->getAttachments(), "_id");');
        $this->assertSame([$file], $stored, 'the photo keeps its file');
    }

    // Catches: the editor's removal of a file not taking effect (the file still on the post)
    public function testThePostsEditorRemovesAFileAndThePostNoLongerListsIt(): void
    {
        $this->seedPermalinkContent();
        $photo = '00000000000040008000000000000063';
        $file = '00000000000040008000000000000013';

        $answer = $this->site()->request('POST', '/attachment/' . $photo . '/' . $file . '/', $this->asViewer('owner'), ['__bTk' => $this->tokenOf('owner')]);

        $this->assertSame(302, $answer->status);
        $stored = $this->runInSite('$photo = \Idno\Common\Entity::getByID("' . $photo . '"); return array_column($photo->getAttachments(), "_id");');
        $this->assertSame([], $stored, 'the post no longer lists the file');
    }

    // Catches: a member who may read a post but not edit it (valid token) removing its file
    public function testAMemberWhoMayNotEditThePostCannotRemoveItsFile(): void
    {
        $this->seedPermalinkContent();
        $photo = '00000000000040008000000000000063';
        $file = '00000000000040008000000000000013';

        $answer = $this->site()->request('POST', '/attachment/' . $photo . '/' . $file . '/', $this->asViewer('member'), ['__bTk' => $this->tokenOf('member')]);

        $this->assertSame(403, $answer->status);
        $stored = $this->runInSite('$photo = \Idno\Common\Entity::getByID("' . $photo . '"); return array_column($photo->getAttachments(), "_id");');
        $this->assertSame([$file], $stored);
    }
}
