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
     * @return array{path: string, id: string}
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
            \$group->addMember(\$member->getUUID());
            \$group->save(true);
            \$access = \$group->getUUID();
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
}
