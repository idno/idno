<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * Who can read and who can edit a member's post, as the people asking see it: the answers a member, another member and a visitor get.
 */
final class AccessByIdentityTest extends PrivateSiteTestCase
{
    private const PASSWORD = 'correct-horse-battery-9';

    /**
     * A member's post, made by site code with the member signed in (for a group, in a group of the member's with another member in it), and its address.
     *
     * @return array{path: string, id: string} the post's address path and record id
     */
    private function postFor(string $owner, string $access, string $body, ?string $member = null): array
    {
        return $this->runInSite(<<<PHP
        \$owner = \Idno\Entities\User::getByHandle({$this->literal($owner)});
        \Idno\Core\Idno::site()->session()->logUserOn(\$owner);
        \$access = {$this->literal($access)};
        if (\$access === 'GROUP') {
            \$group = new \Idno\Entities\AccessGroup();
            \$group->title = 'Friends';
            \$group->setOwner(\$owner);
            \$group->save(true);
            \$member = \Idno\Entities\User::getByHandle({$this->literal($member)});
            \$group->addMember(\$member->getID());
            \$group->save(true);
            \$access = \$group->getID();
        }
        \$post = new \IdnoPlugins\Status\Status();
        \$post->body = {$this->literal($body)};
        \$post->setOwner(\$owner);
        \$post->setAccess(\$access);
        \$post->save(true);
        return ['path' => (string) parse_url(\$post->getURL(), PHP_URL_PATH), 'id' => \$post->getID()];
        PHP);
    }

    /** Catches: a group reference that no longer matches, hiding a post from its readers or showing it to others. */
    public function testAGroupPostIsReadByItsMembersAndHiddenFromOthers(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $this->addUser('cal');
        $a = $this->loginCookie('ada', self::PASSWORD);
        $b = $this->loginCookie('bea', self::PASSWORD);
        $c = $this->loginCookie('cal', self::PASSWORD);
        $post = $this->postFor('ada', 'GROUP', 'groupmarkerwords for the friends', 'bea');

        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $a])->status, 'the owner reads it');
        $read = $this->site()->request('GET', $post['path'], ['Cookie' => $b]);
        $this->assertSame(200, $read->status, 'a member of the group reads it');
        $this->assertStringContainsString('groupmarkerwords', $read->body);
        $this->assertStringContainsString('groupmarkerwords', $this->site()->request('GET', 'content/all', ['Cookie' => $b])->body, 'and sees it in the stream');

        // what a post that is not there answers (the address does not tell which posts exist)
        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;
        $this->assertNotSame(200, $missing);
        foreach (['another member' => ['Cookie' => $c], 'a visitor' => []] as $who => $headers) {
            $this->assertSame($missing, $this->site()->request('GET', $post['path'], $headers)->status, $who . ' finds nothing at its address');
            $stream = $this->site()->request('GET', 'content/all', $headers);
            $this->assertSame(200, $stream->status, $who . ' gets the stream');
            $this->assertStringNotContainsString('groupmarkerwords', $stream->body, $who . ' does not see it in the stream');
        }
    }

    /** Catches: an owner comparison that stops matching, locking a member out of their own post. */
    public function testOnlyTheOwnerAndAnAdministratorCanEditAPost(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $this->addUser('bea');
        $post = $this->postFor('ada', 'PUBLIC', 'a post of ada');
        $edit = 'edit/' . $post['id'];

        foreach (['ada', 'root'] as $handle) {
            $page = $this->site()->request('GET', $edit, ['Cookie' => $this->loginCookie($handle, self::PASSWORD)]);
            $this->assertSame(200, $page->status, $handle . ' opens the edit page');
            $this->assertStringContainsString('a post of ada', $page->body, $handle . ' sees the post in the form');
        }
        foreach (['another member' => ['Cookie' => $this->loginCookie('bea', self::PASSWORD)], 'a visitor' => []] as $who => $headers) {
            $refused = $this->site()->request('GET', $edit, $headers);
            $this->assertSame(302, $refused->status, $who . ' is sent away from the edit page');
            $this->assertStringNotContainsString('a post of ada', $refused->body, $who . ' is not shown the post in a form');
            $this->assertSame($post['path'], parse_url((string) $refused->header('Location'), PHP_URL_PATH), $who . ' is sent to the post');
        }
    }

    /**
     * A post written the way the site will write one later: its owner and access held as record ids (written onto the entity directly: nothing
     * writes them yet), in a group of the owner's with another member in it whose lists hold ids too. A file stored for it, and an optional state
     * ('draft' or a closed owner).
     *
     * @return array{path: string, id: string, file: string, owner: string, access: string} the post's address path, record id, stored file, owner and access
     */
    private function postByIds(string $owner, string $member, string $body, string $state = ''): array
    {
        return $this->runInSite(<<<PHP
        \$owner = \Idno\Entities\User::getByHandle({$this->literal($owner)});
        \$member = \Idno\Entities\User::getByHandle({$this->literal($member)});
        \Idno\Core\Idno::site()->session()->logUserOn(\$owner);
        \$group = new \Idno\Entities\AccessGroup();
        \$group->title = 'Friends';
        \$group->setOwner(\$owner);
        \$group->save(true);
        \$group->owner = \$owner->getID();
        \$group->read = [\$owner->getID(), \$member->getID()];
        \$group->write = [\$owner->getID(), \$member->getID()];
        \$group->admin = [\$owner->getID()];
        \$group->save(true);
        \$post = new \IdnoPlugins\Status\Status();
        \$post->body = {$this->literal($body)};
        \$post->setOwner(\$owner);
        \$post->setAccess(\$group->getID());
        \$post->owner = \$owner->getID();
        \$post->access = \$group->getID();
        if ({$this->literal($state)} === 'draft') {
            \$post->publish_status = 'draft';
        }
        \$post->save(true);
        \$site = \Idno\Core\Idno::site();
        \$site->config()->host = (string) parse_url(\$site->config()->getURL(), PHP_URL_HOST);
        \$file = '00000000000040008000000000000f77';
        \$stream = fopen('php://memory', 'w+');
        fwrite(\$stream, 'attachedbytes');
        rewind(\$stream);
        \Idno\Core\Idno::container()->get(\Idno\Storage\Files\FileStore::class)->storeAs(\$file, \$stream, ['filename' => 'a.txt', 'mime_type' => 'text/plain', 'attached_entity_id' => \$post->getID()]);
        if ({$this->literal($state)} === 'closed') {
            \$owner->close();
        }
        return ['path' => (string) parse_url(\$post->getURL(), PHP_URL_PATH), 'id' => \$post->getID(), 'file' => \$file, 'owner' => \$post->owner, 'access' => \$post->access];
        PHP);
    }

    /** Catches: a reader that understands only one shape, so posts saved later lose their owner or readers. */
    public function testAPostOwnedAndSharedByIdIsReadAndEditedAsOneOwnedByUuid(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $this->addUser('cal');
        $a = $this->loginCookie('ada', self::PASSWORD);
        $b = $this->loginCookie('bea', self::PASSWORD);
        $c = $this->loginCookie('cal', self::PASSWORD);
        $post = $this->postByIds('ada', 'bea', 'idmarkerwords for the friends');
        $this->assertStringNotContainsString('/', $post['owner'] . $post['access'], 'the post holds record ids, not addresses');

        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $a])->status, 'the owner reads it');
        $this->assertSame(200, $this->site()->request('GET', 'edit/' . $post['id'], ['Cookie' => $a])->status, 'the owner opens the edit page');
        $read = $this->site()->request('GET', $post['path'], ['Cookie' => $b]);
        $this->assertSame(200, $read->status, 'a member of the group reads it');
        $this->assertStringContainsString('idmarkerwords', $this->site()->request('GET', 'content/all', ['Cookie' => $b])->body, 'and sees it in the stream');
        $this->assertSame(200, $this->site()->request('GET', 'edit/' . $post['id'], ['Cookie' => $b])->status, 'a member of the group\'s write list opens the edit page');
        $this->assertSame(302, $this->site()->request('GET', 'edit/' . $post['id'], ['Cookie' => $c])->status, 'another member is sent away from it');

        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;
        foreach (['another member' => ['Cookie' => $c], 'a visitor' => []] as $who => $headers) {
            $this->assertSame($missing, $this->site()->request('GET', $post['path'], $headers)->status, $who . ' finds nothing at its address');
            $this->assertStringNotContainsString('idmarkerwords', $this->site()->request('GET', 'content/all', $headers)->body, $who . ' does not see it in the stream');
        }
    }

    /** Catches: a member's profile, and drafts page, losing the posts whose owner is held as a record id. */
    public function testAMembersProfileAndDraftsListPostsOwnedByRecordId(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $a = $this->loginCookie('ada', self::PASSWORD);
        $this->postByIds('ada', 'bea', 'draftmarkerwords', 'draft');
        $drafts = $this->site()->request('GET', 'drafts/', ['Cookie' => $a]);
        $this->assertStringContainsString('draftmarkerwords', $drafts->body, 'the owner finds their draft');
        $this->assertStringNotContainsString('draftmarkerwords', $this->site()->request('GET', 'drafts/', ['Cookie' => $this->loginCookie('bea', self::PASSWORD)])->body, 'and another member does not');

        $this->runInSite(<<<'PHP'
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'profilemarkerwords';
        $post->setAccess('PUBLIC');
        $post->owner = \Idno\Entities\User::getByHandle('ada')->getID();
        $post->save(true);
        PHP);
        $this->assertStringContainsString('profilemarkerwords', $this->site()->request('GET', 'profile/ada')->body, 'a visitor finds the post on the member\'s profile');
    }

    /** Catches: the posts of an account being deleted, held by record id, staying readable and listed. */
    public function testAClosedAccountsPostOwnedByRecordIdIsHiddenFromEveryoneButAnAdministrator(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $this->addUser('bea');
        $b = $this->loginCookie('bea', self::PASSWORD);
        $post = $this->postByIds('ada', 'bea', 'closedmarkerwords', 'closed');

        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;
        $this->assertSame($missing, $this->site()->request('GET', $post['path'], ['Cookie' => $b])->status, 'a member of its group finds nothing at its address');
        $this->assertStringNotContainsString('closedmarkerwords', $this->site()->request('GET', 'content/all', ['Cookie' => $b])->body);
        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $this->loginCookie('root', self::PASSWORD)])->status, 'an administrator still reads it');
    }

    /** Catches: the file of a group's post, whose parent is held by record id, served to everyone as if nothing were attached. */
    public function testAFileOfAGroupPostHeldByRecordIdIsServedToTheGroupAndNotToOthers(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $this->addUser('cal');
        $post = $this->postByIds('ada', 'bea', 'filemarkerwords');
        $path = 'file/' . $post['file'] . '/a.txt';

        $this->assertSame(200, $this->site()->request('GET', $path, ['Cookie' => $this->loginCookie('bea', self::PASSWORD)])->status, 'a member of the group is served it');
        $missing = $this->site()->request('GET', 'file/' . str_repeat('0', 32) . '/a.txt')->status;
        $this->assertSame($missing, $this->site()->request('GET', $path, ['Cookie' => $this->loginCookie('cal', self::PASSWORD)])->status, 'another member finds nothing');
        $this->assertSame($missing, $this->site()->request('GET', $path)->status, 'and a visitor gets the same answer, not an error');
    }

    /** Catches: someone removed from a group (or unfollowed) who keeps reading its posts because the list held them under the other shape. */
    public function testAMemberRemovedFromAGroupHeldByIdLosesAccess(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $b = $this->loginCookie('bea', self::PASSWORD);
        $post = $this->postByIds('ada', 'bea', 'removedmarkerwords');
        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $b])->status, 'a member reads it');

        $this->runInSite(<<<'PHP'
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
        $group = \Idno\Entities\AccessGroup::getOne(['title' => 'Friends']);
        $bea = \Idno\Entities\User::getByHandle('bea');
        $group->removeMember($bea->getID());
        $group->removeMember($bea->getID(), 'write');
        $group->save(true);
        return true;
        PHP);
        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;
        $this->assertSame($missing, $this->site()->request('GET', $post['path'], ['Cookie' => $b])->status, 'removed, they find nothing at its address');
        $this->assertStringNotContainsString('removedmarkerwords', $this->site()->request('GET', 'content/all', ['Cookie' => $b])->body);
    }

    /** Catches: a removed member's posts, owned by id, surviving the removal and becoming readable again. */
    public function testRemovingAnAccountDeletesItsPostsHeldByRecordId(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $post = $this->postByIds('ada', 'bea', 'removalmarkerwords');
        $left = $this->runInSite(<<<'PHP'
        $site = \Idno\Core\Idno::site();
        $site->db()->setIgnoreAccess(true);
        $ada = \Idno\Entities\User::getByHandle('ada');
        $ada->close();
        $ada->removeAccount(100, 30.0);
        return [
            \Idno\Entities\User::getByHandle('ada') === false,
            \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->count('entities', \Idno\Storage\Criteria::fromLegacyArray(['entity_subtype' => \IdnoPlugins\Status\Status::class])),
        ];
        PHP, true);
        $this->assertSame([true, 0], $left, 'the account is gone and so is the post it owned by record id');
    }

    /**
     * Makes a group of the owner's with the member in it.
     *
     * @return string the record id of a group the owner made, with the member in it
     */
    private function groupOf(string $owner, string $member, string $title): string
    {
        return (string) $this->runInSite(<<<PHP
        \$owner = \Idno\Entities\User::getByHandle({$this->literal($owner)});
        \Idno\Core\Idno::site()->session()->logUserOn(\$owner);
        \$group = new \Idno\Entities\AccessGroup();
        \$group->title = {$this->literal($title)};
        \$group->setOwner(\$owner);
        \$group->save(true);
        \$group->addMember(\Idno\Entities\User::getByHandle({$this->literal($member)})->getID());
        \$group->save(true);
        return \$group->getID();
        PHP);
    }

    /**
     * Reads the access value stored for the post whose body is these words.
     *
     * @return string what is stored as the access of the post with the words
     */
    private function storedAccessOf(string $words): string
    {
        return (string) $this->runInSite(<<<PHP
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
        \$post = \IdnoPlugins\Status\Status::getOne(['body' => {$this->literal($words)}]);
        return \$post ? \$post->access : null;
        PHP);
    }

    /** Catches: a member offered, or able to post into, a group they cannot publish to: what the form sends is one of their own choices, and anything else is private to them. */
    public function testAccessFormOffersTheMembersOwnGroupsById(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $this->addUser('cal');
        $adas = $this->groupOf('ada', 'cal', 'Adas friends');
        $beas = $this->groupOf('bea', 'cal', 'Beas friends');
        $b = $this->loginCookie('bea', self::PASSWORD);
        $c = $this->loginCookie('cal', self::PASSWORD);
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $b])->body;
        $this->assertStringContainsString($beas, $form, 'the form offers the member\'s own group by its id');
        $this->assertStringNotContainsString($adas, $form, 'and not another member\'s');

        $beaId = (string) $this->runInSite('return \Idno\Entities\User::getByHandle(\'bea\')->getID();');
        $adaId = (string) $this->runInSite('return \Idno\Entities\User::getByHandle(\'ada\')->getID();');
        $adasPublic = (string) $this->runInSite('return \Idno\Entities\AccessGroup::getByID(' . $this->literal($adas) . ')->publicId();');
        $beasPublic = (string) $this->runInSite('return \Idno\Entities\AccessGroup::getByID(' . $this->literal($beas) . ')->publicId();');

        $this->publishStatus($b, 'sharedwithbeasgroup', [], $beas);
        $this->assertSame($beas, $this->storedAccessOf('sharedwithbeasgroup'), 'a group the member owns is kept');
        $this->assertStringContainsString('sharedwithbeasgroup', $this->site()->request('GET', 'content/all', ['Cookie' => $c])->body, 'its members see the post');

        $this->publishStatus($b, 'privatebyownid', [], $beaId);
        $this->assertSame($beaId, $this->storedAccessOf('privatebyownid'), 'the member\'s own id is private to them');

        $calId = (string) $this->runInSite('return \Idno\Entities\User::getByHandle(\'cal\')->getID();');
        $this->publishStatus($c, 'readerintogroupmarker', [], $adas);
        $this->assertSame($calId, $this->storedAccessOf('readerintogroupmarker'), 'a member who may only read a group cannot post into it: private to them');

        foreach (['another member\'s group' => $adas, 'another member\'s group by its address' => $adasPublic, 'the member\'s own group by its address' => $beasPublic, 'another member' => $adaId, 'something made up' => 'nobody-knows'] as $what => $value) {
            $words = 'outsidemarker' . md5($what);
            $this->publishStatus($b, $words, [], $value);
            $this->assertSame($beaId, $this->storedAccessOf($words), $what . ' is stored as private to the member');
            $this->assertStringNotContainsString($words, $this->site()->request('GET', 'content/all', ['Cookie' => $c])->body, $what . ': the group\'s members do not see it');
        }
    }

    /**
     * Reads the stored record of the post whose body is these words, through the record store.
     *
     * @return array<string, mixed> the stored record of the post with the words (read through the store, as written)
     */
    private function storedRecordOf(string $words): array
    {
        return (array) $this->runInSite(<<<PHP
        \$found = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->find('entities', \Idno\Storage\Criteria::fromLegacyArray(['entity_subtype' => \IdnoPlugins\Status\Status::class, 'body' => {$this->literal($words)}]), 1, 0);
        return \$found[0] ?? [];
        PHP);
    }

    /** A private post of the member: its owner and access are the member's record id. @return array{path: string, id: string} */
    private function privatePostOf(string $handle, string $words): array
    {
        return $this->runInSite(<<<PHP
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
        \$owner = \Idno\Entities\User::getByHandle({$this->literal($handle)});
        \$post = new \IdnoPlugins\Status\Status();
        \$post->body = {$this->literal($words)};
        \$post->setOwner(\$owner);
        \$post->setAccess(\$owner->getID());
        \$post->save(true);
        return ['path' => (string) parse_url(\$post->getURL(), PHP_URL_PATH), 'id' => \$post->getID()];
        PHP);
    }

    /** Edits a status through its form with the access field given ($access: a string or array as sent, null to leave the field out), as the member signed in with the cookie. */
    private function editStatusSending(string $cookie, string $id, string $words, string|array|null $access): void
    {
        $form = $this->site()->request('GET', 'status/edit/' . $id, ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status);
        $this->assertSame(1, preg_match('#<form action="([^"]*)" method="post"#', $form->body, $action));
        $path = (string) parse_url(html_entity_decode($action[1]), PHP_URL_PATH);
        $fields = ['body' => $words] + ($access === null ? [] : ['access' => $access]);
        $response = $this->site()->request('POST', $path, ['Cookie' => $cookie], $this->formToken($form->body, $path) + $fields);
        $this->assertSame(302, $response->status, substr($response->body, 0, 500));
    }

    /** Edits a status through its form, sending the access the form holds, as the member signed in with the cookie. */
    private function editStatus(string $cookie, string $id, string $words): void
    {
        $form = $this->site()->request('GET', 'status/edit/' . $id, ['Cookie' => $cookie]);
        $this->assertSame(200, $form->status);
        $this->assertSame(1, preg_match('#<form action="([^"]*)" method="post"#', $form->body, $action));
        $path = (string) parse_url(html_entity_decode($action[1]), PHP_URL_PATH);
        $this->assertSame(1, preg_match('#name="access"[^>]*value="([^"]*)"#', $form->body, $access));
        $response = $this->site()->request('POST', $path, ['Cookie' => $cookie], $this->formToken($form->body, $path) + ['body' => $words, 'access' => html_entity_decode($access[1])]);
        $this->assertSame(302, $response->status, substr($response->body, 0, 500));
    }

    /** Catches: a private post becoming public when a form or client omits the access field. */
    public function testEditingAPrivatePostWithoutAnAccessValueKeepsItPrivate(): void
    {
        $this->addUser('ada');
        $a = $this->loginCookie('ada', self::PASSWORD);
        $adaId = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');
        $this->publishStatus($a, 'quietmarker', [], $adaId);
        $id = $this->storedRecordOf('quietmarker')['_id'];

        $this->editStatusSending($a, $id, 'quietmarker one', null);
        $this->assertSame($adaId, $this->storedAccessOf('quietmarker one'), 'an edit that sends no access keeps the post private');
        $this->editStatusSending($a, $id, 'quietmarker two', '');
        $this->assertSame($adaId, $this->storedAccessOf('quietmarker two'), 'and so does an empty one');
        $this->editStatusSending($a, $id, 'quietmarker three', ['x']);
        $this->assertSame($adaId, $this->storedAccessOf('quietmarker three'), 'a list is not one of the member\'s choices: private to them');
        $this->assertStringNotContainsString('quietmarker', $this->site()->request('GET', 'content/all')->body, 'a visitor finds none of them');

        $this->publishStatus($a, 'newlistmarker', [], 'PUBLIC');
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $a]);
        $this->site()->request('POST', 'status/edit/', ['Cookie' => $a], $this->formToken($form->body, 'status/edit/') + ['body' => 'newlistmarker two', 'access' => ['x']]);
        $this->assertSame($adaId, $this->storedAccessOf('newlistmarker two'), 'a new post that sends a list is private to the member');
        $form = $this->site()->request('GET', 'status/edit?body=x', ['Cookie' => $a]);
        $this->site()->request('POST', 'status/edit/', ['Cookie' => $a], $this->formToken($form->body, 'status/edit/') + ['body' => 'newnonemarker']);
        $this->assertSame('PUBLIC', $this->storedAccessOf('newnonemarker'), 'a new post that sends no access is as public as it was');
    }

    /** Catches: an administrator's edit taking a post away from its owner. */
    public function testAnUnknownAccessValueOnAnotherMembersPostLeavesItToItsOwner(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $this->addUser('bea');
        $adaId = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');
        $post = $this->privatePostOf('ada', 'adasownmarker');
        $this->assertMatchesRegularExpression('#&quot;label&quot;:&quot;Private&quot;#', $this->site()->request('GET', 'status/edit/' . $post['id'], ['Cookie' => $this->loginCookie('root', self::PASSWORD)])->body, 'the administrator\'s form says the post is private');
        $this->editStatusSending($this->loginCookie('root', self::PASSWORD), $post['id'], 'adasownmarker edited', 'nobody-knows');

        $record = $this->storedRecordOf('adasownmarker edited');
        $this->assertSame($adaId, $record['access'], 'the post stays private to its owner, not to the editor');
        $a = $this->loginCookie('ada', self::PASSWORD);
        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $a])->status, 'the owner reads it');
        $this->assertStringContainsString('adasownmarker edited', $this->site()->request('GET', 'content/all', ['Cookie' => $a])->body, 'and finds it in the lists');
        $this->assertStringNotContainsString('adasownmarker', $this->site()->request('GET', 'content/all', ['Cookie' => $this->loginCookie('bea', self::PASSWORD)])->body, 'another member does not');
        $this->assertStringNotContainsString('adasownmarker', $this->site()->request('GET', 'content/all')->body, 'nor does a visitor');
    }

    /** Catches: a post saved through the editor losing its group or owner when references become ids. */
    public function testANewPostSharedWithAGroupStoresIdsAndStaysReadableToTheGroup(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $this->addUser('cal');
        $group = $this->groupOf('ada', 'bea', 'Friends');
        $a = $this->loginCookie('ada', self::PASSWORD);
        $location = $this->publishStatus($a, 'idsstoredmarker', [], $group);
        $path = (string) parse_url($location, PHP_URL_PATH);

        $record = $this->storedRecordOf('idsstoredmarker');
        $ids = $this->runInSite('return [\Idno\Entities\User::getByHandle("ada")->getID(), \Idno\Entities\User::getByHandle("bea")->getID()];');
        $this->assertSame($ids[0], $record['owner'], 'the owner is held as the member\'s record id');
        $this->assertSame($group, $record['access'], 'the access is held as the group\'s record id');
        $lists = $this->runInSite('$g = \Idno\Entities\AccessGroup::getByID(' . $this->literal($group) . '); return [$g->owner, $g->read, $g->write, $g->admin];');
        $this->assertSame([$ids[0], [$ids[0], $ids[1]], [$ids[0]], [$ids[0]]], [$lists[0], $lists[1], array_slice($lists[2], 0, 1), $lists[3]], 'the group is owned by, and lists its members by, record id');

        $this->assertSame(200, $this->site()->request('GET', $path, ['Cookie' => $a])->status, 'the owner reads it');
        $this->assertSame(200, $this->site()->request('GET', $path, ['Cookie' => $this->loginCookie('bea', self::PASSWORD)])->status, 'a member of the group reads it');
        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;
        $this->assertSame($missing, $this->site()->request('GET', $path, ['Cookie' => $this->loginCookie('cal', self::PASSWORD)])->status, 'another member does not');
    }

    /** Catches: ownership moving to whoever saved last. */
    public function testAnAdministratorEditingAPostDoesNotBecomeItsOwner(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $post = $this->privatePostOf('ada', 'adasprivatemarker');
        $this->editStatus($this->loginCookie('root', self::PASSWORD), $post['id'], 'adasprivatemarker edited by root');

        $record = $this->storedRecordOf('adasprivatemarker edited by root');
        $ada = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');
        $this->assertSame($ada, $record['owner'], 'the post is still the member\'s, now held by record id');
        $this->assertSame($ada, $record['access'], 'and still private to them');
        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $this->loginCookie('ada', self::PASSWORD)])->status, 'the member reads it');
    }

    /**
     * Makes a post of ada's, shared with a group bea is in, then stores it as the test says (a stored value rewritten as it is saved: the site's own
     * writers never leave one).
     *
     * @return array{path: string, id: string, owner: string, group: string} the post's address path and record id, and the record ids of its owner and group
     */
    private function postStoredAs(string $owner, string $access, string $reads, string $words): array
    {
        return $this->runInSite(<<<PHP
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
        \$ada = \Idno\Entities\User::getByHandle('ada');
        \$bea = \Idno\Entities\User::getByHandle('bea');
        \$group = new \Idno\Entities\AccessGroup();
        \$group->title = 'Friends';
        \$group->setOwner(\$ada);
        \$group->addMember(\$bea->getID());
        \$group->save(true);
        \$post = new \IdnoPlugins\Status\Status();
        \$post->body = {$this->literal($words)};
        \$post->setOwner(\$ada);
        \$post->setAccess(\$group->getID());
        \$post->save(true);
        \$values = ['ada-public' => \$ada->publicId(), 'ada-id' => \$ada->getID(), 'group-public' => \$group->publicId(), 'group-id' => \$group->getID(), 'bea-public' => \$bea->publicId()];
        \$records = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        \$record = \$records->findById('entities', \$post->getID());
        \$record['owner'] = \$values[{$this->literal($owner)}];
        \$record['access'] = \$values[{$this->literal($access)}];
        \$records->save('entities', \$record);
        if ({$this->literal($reads)} === 'bea-public') {
            \$stored = \$records->findById('entities', \$group->getID());
            \$stored['read'] = [\$values['ada-id'], \$values['bea-public']];
            \$records->save('entities', \$stored);
        }
        return ['path' => (string) parse_url(\$post->getURL(), PHP_URL_PATH), 'id' => \$post->getID(), 'owner' => \$record['owner'], 'group' => \$group->getID()];
        PHP);
    }

    /** Catches: a stored reference that was not converted still granting access: an owner held as a public id is nobody's. */
    public function testAPostWhoseOwnerIsAPublicIdIsEditableByNobodyButAnAdministrator(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $this->addUser('bea');
        $post = $this->postStoredAs('ada-public', 'group-id', 'bea-id', 'unconvertedownerwords');
        $this->assertStringContainsString('/', $post['owner'], 'a control: the owner is stored as an older site stored it');
        $edit = 'edit/' . $post['id'];

        $page = $this->site()->request('GET', $edit, ['Cookie' => $this->loginCookie('root', self::PASSWORD)]);
        $this->assertSame(200, $page->status, 'an administrator opens the edit page');
        $this->assertStringContainsString('unconvertedownerwords', $page->body);
        foreach (['the member the address names' => 'ada', 'another member' => 'bea'] as $who => $handle) {
            $refused = $this->site()->request('GET', $edit, ['Cookie' => $this->loginCookie($handle, self::PASSWORD)]);
            $this->assertSame(302, $refused->status, $who . ' is sent away from the edit page');
            $this->assertStringNotContainsString('unconvertedownerwords', $refused->body, $who . ' is not shown the post in a form');
        }
    }

    /**
     * Catches: a post an older site stored with its owner and its audience as public ids staying that way once someone saves it (it would stay out of the
     * owner's and the group's reach), or the administrator who saved it becoming its owner.
     */
    public function testAnAdministratorSavingAPostHeldByPublicIdsStoresIdsAndLeavesItsOwner(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $this->addUser('bea');
        $post = $this->postStoredAs('ada-public', 'group-public', 'bea-id', 'oldpublicidswords');
        $this->assertStringContainsString('/', $post['owner'], 'a control: the owner is stored as an older site stored it');

        $this->editStatusSending($this->loginCookie('root', self::PASSWORD), $post['id'], 'oldpublicidswords saved by root', null);

        $record = $this->storedRecordOf('oldpublicidswords saved by root');
        $ada = (string) $this->runInSite('return \Idno\Entities\User::getByHandle("ada")->getID();');
        $this->assertSame($ada, $record['owner'], 'the owner is stored by id and is still ada, not the administrator');
        $this->assertSame($post['group'], $record['access'], 'the audience is stored by id');
        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $this->loginCookie('bea', self::PASSWORD)])->status, 'the group reads it');
    }

    /** Catches: a stored access that is a group's public id still showing a private post to the group's members. */
    public function testAPostWhoseAccessIsAGroupsPublicIdIsReadByNoOneButAnAdministrator(): void
    {
        $this->addUser('root', self::PASSWORD, null, true);
        $this->addUser('ada');
        $this->addUser('bea');
        $post = $this->postStoredAs('ada-id', 'group-public', 'bea-id', 'unconvertedaccesswords');
        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;

        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $this->loginCookie('root', self::PASSWORD)])->status, 'an administrator reads it');
        $b = $this->loginCookie('bea', self::PASSWORD);
        $this->assertSame($missing, $this->site()->request('GET', $post['path'], ['Cookie' => $b])->status, 'a member of the group finds nothing at its address');
        $this->assertStringNotContainsString('unconvertedaccesswords', $this->site()->request('GET', 'content/all', ['Cookie' => $b])->body, 'and does not see it in the stream');
        $this->assertSame($missing, $this->site()->request('GET', $post['path'])->status, 'nor does a visitor');
    }

    /** Catches: a group whose member list holds public ids still showing its posts to the people it names. */
    public function testAGroupWhoseMemberListHoldsPublicIdsShowsItsPostsToNoOne(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $post = $this->postStoredAs('ada-id', 'group-id', 'bea-public', 'unconvertedmemberwords');
        $missing = $this->site()->request('GET', 'view/00000000-0000-4000-8000-000000000000')->status;

        $this->assertSame(200, $this->site()->request('GET', $post['path'], ['Cookie' => $this->loginCookie('ada', self::PASSWORD)])->status, 'the owner reads it');
        $b = $this->loginCookie('bea', self::PASSWORD);
        $this->assertSame($missing, $this->site()->request('GET', $post['path'], ['Cookie' => $b])->status, 'the member the list names by address finds nothing at its address');
        $this->assertStringNotContainsString('unconvertedmemberwords', $this->site()->request('GET', 'content/all', ['Cookie' => $b])->body, 'and does not see it in the stream');
    }
}
