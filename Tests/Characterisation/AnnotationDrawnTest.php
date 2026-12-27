<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * What a comment or a like a member made is drawn as, and who it is the work of, once its author is stored as a member's id and its addresses are made
 * when it is drawn: the published fields are the ones they always were, a site that moved still finds its older comments, and no address a request or a
 * remote page supplies makes anyone the author of anything. Each test starts a site of its own.
 */
final class AnnotationDrawnTest extends PrivateSiteTestCase
{
    /** @return array{id: string, path: string} a post of Ada's */
    private function post(): array
    {
        $this->addUser('ada');
        $this->addUser('bea');

        return $this->runInSite(<<<'PHP'
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note with comments';
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->save(true);
        return ['id' => (string) $post->getID(), 'path' => ltrim((string) parse_url($post->getURL(), PHP_URL_PATH), '/')];
        PHP);
    }

    /** Bea's like and reply, made as the post page makes them. */
    private function beaAnnotates(string $id): void
    {
        $this->assertTrue($this->runInSite(<<<PHP
        \$post = \Idno\\Common\\Entity::getByID({$this->literal($id)});
        \$bea = \Idno\\Entities\\User::getByHandle('bea');
        \$post->addAnnotation('like', \$bea->getTitle(), \$bea->getURL(), \$bea->getIcon(), '', null, null, '', ['owner_id' => (string) \$bea->getID()], true, true);
        \$post->addAnnotation('reply', \$bea->getTitle(), \$bea->getURL(), \$bea->getIcon(), 'Bea answers.', null, null, '', ['owner_id' => (string) \$bea->getID()], true, true);
        return true;
        PHP));
    }

    /**
     * Logs the member in with the tests' common password.
     *
     * @param string $handle The member's handle.
     * @return string The cookie header of the session.
     */
    private function cookieOf(string $handle): string
    {
        return $this->loginCookie($handle, 'correct-horse-battery-9');
    }

    /**
     * Asks the site for the form token of a session.
     *
     * @param HttpSiteClient $client The client to ask through.
     * @param string $cookie The cookie header of the session the token belongs to.
     * @return string The form token.
     */
    private function tokenFor(HttpSiteClient $client, string $cookie): string
    {
        $answer = $client->request('GET', '/service/security/csrftoken/', ['Cookie' => $cookie, 'X-Requested-With' => 'XMLHttpRequest']);
        $token = trim($answer->body);
        $decoded = json_decode($token, true);
        if (is_array($decoded)) {
            $token = (string) ($decoded['token'] ?? $decoded['csrf'] ?? reset($decoded));
        }

        return $token;
    }

    /** Catches: a post's JSON (and so every reader of it) given a new field, or the old ones in a new order, for each comment a member makes. */
    public function testAMembersCommentAndLikeAreDrawnWithTheFieldsTheyAlwaysHad(): void
    {
        $post = $this->post();
        $this->beaAnnotates($post['id']);

        $json = $this->site()->request('GET', $post['path'] . '?_t=json');
        $this->assertSame(200, $json->status);
        $this->assertStringNotContainsString('owner_id', $json->body, 'the member\'s id is what is stored, not what is published');
        $annotations = $json->json()['object']['annotations'];
        // the fields of an annotation a site made, in the order the first release of the field list gave them (permalink, the author's name, address and picture,
        // the words, the time, the title, and the mark that the site made it)
        $fields = ['permalink', 'owner_name', 'owner_url', 'owner_image', 'content', 'time', 'title', 'made_here'];
        foreach (['like', 'reply'] as $kind) {
            $this->assertCount(1, $annotations[$kind]);
            $drawn = array_values($annotations[$kind])[0];
            $this->assertSame($fields, array_keys($drawn), $kind);
            $this->assertSame('Bea', $drawn['owner_name']);
            $this->assertStringStartsWith($this->baseUrl() . $post['path'] . '/annotations/', $drawn['permalink']);
            $this->assertStringStartsWith($this->baseUrl() . $post['path'] . '/annotations/', (string) array_key_first($annotations[$kind]), 'a comment is listed under the address it has');
        }
    }

    /** Catches: what other servers are given for a photo's file moved to the address of a CDN that does not serve ActivityPub's files. */
    public function testAPhotoGivenToOtherServersIsOnTheSitesOwnHostWhateverTheCdnIs(): void
    {
        $this->addUser('ada');
        $urls = $this->runInSite(<<<'PHP'
        \Idno\Core\Idno::site()->config()->attachment_base_host = 'cdn.example';
        $photo = new \IdnoPlugins\Photo\Photo();
        $photo->attachments = [['_id' => '0000000000004000800000000000aa01', 'filename' => 'p.png', 'mime-type' => 'image/png', 'url' => \Idno\Core\Idno::site()->config()->getURL() . 'file/0000000000004000800000000000aa01/p.png']];
        $photo->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $photo->setAccess('PUBLIC');
        $photo->setPublishStatus('published');
        $photo->save(true);
        // what other servers are given is the object the site builds for the post
        $formatted = array_map(fn ($attachment) => $attachment['url'], \IdnoPlugins\ActivityPub\ActivityBuilder::buildObject($photo)['attachment'] ?? []);
        $shown = array_map(fn ($attachment) => $attachment['url'], $photo->getAttachments());
        $photo->delete();
        return ['federated' => array_values($formatted), 'shown' => array_values($shown), 'site' => \Idno\Core\Idno::site()->config()->getURL()];
        PHP);

        $this->assertSame([$urls['site'] . 'file/0000000000004000800000000000aa01/p.png'], $urls['federated']);
        $this->assertStringContainsString('cdn.example', $urls['shown'][0], 'a page still shows the file from the CDN');
    }

    /** Catches: a comment made before a site moved linking to a dead page, and its author unable to delete it by its address. */
    public function testACommentStoredUnderAnOlderAddressOfTheSiteIsFoundByItsIdOnTheMovedSite(): void
    {
        $post = $this->post();
        $old = $this->baseUrl();
        $key = $old . $post['path'] . '/annotations/' . md5('older');
        $foreign = 'http://other.example/' . $post['path'] . '/annotations/' . md5('foreign');
        $this->assertTrue($this->runInSite(<<<PHP
        \$post = \Idno\\Common\\Entity::getByID({$this->literal($post['id'])});
        \$bea = \Idno\\Entities\\User::getByHandle('bea');
        \$made = static fn (string \$key, string \$content): array => ['permalink' => \$key, 'owner_name' => 'Bea', 'content' => \$content, 'time' => time() - 600, 'title' => '', 'made_here' => true, 'owner_id' => (string) \$bea->getID()];
        \$post->annotations = ['reply' => [{$this->literal($key)} => \$made({$this->literal($key)}, 'Made before the site moved.'), {$this->literal($foreign)} => \$made({$this->literal($foreign)}, 'Under another site.')]];
        \$post->save(true);
        return true;
        PHP));

        $moved = $this->startExtraServer(['IDNO_PREVIOUS_ADDRESSES' => $old]);
        $client = new HttpSiteClient($moved);
        $json = $client->request('GET', $post['path'] . '?_t=json');
        $drawn = array_values($json->json()['object']['annotations']['reply'])[0];
        $this->assertSame($moved . $post['path'] . '/annotations/' . md5('older'), $drawn['permalink']);

        $page = $client->request('GET', $post['path'] . '/annotations/' . md5('older'));
        $this->assertSame(200, $page->status, 'the comment\'s own page opens at the address it is drawn with');
        $this->assertStringContainsString('Made before the site moved.', $page->body);

        // a key under the address of another site is nobody's comment on this post
        $this->assertStringNotContainsString('Under another site.', $client->request('GET', $post['path'] . '/annotations/' . md5('foreign'))->body);

        $cookie = $this->cookieOf('bea');
        $answer = $client->request('POST', $post['path'] . '/annotations/' . md5('older') . '/delete', ['Cookie' => $cookie], ['__bTk' => $this->tokenFor($client, $cookie)]);
        $this->assertSame(302, $answer->status, $answer->body);
        $left = $this->runInSite('return array_values(array_map(fn ($a) => $a["content"], \Idno\Common\Entity::getByID(' . $this->literal($post['id']) . ')->annotations["reply"] ?? []));');
        $this->assertSame(['Under another site.'], $left, 'its author deleted it by its id');
    }

    /** Catches: a page that names a member's profile as its author making that member the author, so that their star is lit and they can delete it. */
    public function testAWebmentionNamingAMembersProfileIsNotTheMembersAndIsDrawnAsItSaidItself(): void
    {
        $post = $this->post();
        $bea = $this->runInSite('return \Idno\Entities\User::getByHandle("bea")->getURL();');
        $source = 'http://93.184.216.34/';
        $this->assertTrue($this->runInSite(<<<PHP
        \$post = \Idno\\Common\\Entity::getByID({$this->literal($post['id'])});
        \$post->annotations = ['like' => ['aaaabbbbccccddddeeeeffff00001111' => ['permalink' => 'http://93.184.216.34/like', 'owner_name' => 'Mallory', 'owner_url' => {$this->literal((string) $bea)}, 'owner_image' => '', 'content' => '', 'time' => time(), 'title' => '', 'made_here' => false]]];
        \$post->save(true);
        return true;
        PHP));

        $json = $this->site()->request('GET', $post['path'] . '?_t=json');
        $drawn = array_values($json->json()['object']['annotations']['like'])[0];
        $this->assertSame('Mallory', $drawn['owner_name'], 'drawn as it said itself, not with the name of the member it names');
        $this->assertSame('', $drawn['owner_image']);

        // the post's own page is drawn through the list that decorates annotations with their members
        $own = $this->site()->request('GET', $post['path']);
        $this->assertSame(200, $own->status);
        $this->assertStringContainsString('Mallory', $own->body);
        $this->assertStringNotContainsString('>Bea<', $own->body, 'the member it names is not shown as its author');

        $cookie = $this->cookieOf('bea');
        $page = $this->site()->request('GET', $post['path'] . '/annotations/', ['Cookie' => $cookie]);
        $this->assertStringContainsString('Mallory', $page->body, 'drawn as it said itself, not as the member it names');
        $this->assertStringNotContainsString('>Delete</a>', $page->body, 'the member it names may not delete it');
        $liked = $this->runInSite('$bea = \Idno\Entities\User::getByHandle("bea"); \Idno\Core\Idno::site()->session()->refreshSessionUser($bea); return \Idno\Common\Entity::getByID(' . $this->literal($post['id']) . ')->hasAnnotated("like");');
        $this->assertFalse($liked, 'and does not light their star');
        $this->assertNotSame('', $source);
    }

    /** Catches: an annotation a page sent, which names a member's profile as its author, drawn with that member's current name and picture. */
    public function testAnAnnotationThatIsNotTheSitesIsNotDecoratedWithTheMemberItNames(): void
    {
        $this->addUser('bea');
        $drawn = $this->runInSite(<<<'PHP'
        $bea = \Idno\Entities\User::getByHandle('bea');
        $list = static fn (bool $madeHere): array => ['k' . (int) $madeHere => ['permalink' => $madeHere ? 'k1' : 'http://93.184.216.34/m', 'owner_url' => $bea->getURL(), 'owner_name' => 'Mallory', 'owner_image' => '', 'made_here' => $madeHere]];
        $out = \Idno\Common\Entity::rationalizeAnnotationSubArray($list(false) + $list(true));
        return [$out['k0']['owner_name'], $out['k0']['owner_image'], $out['k1']['owner_name']];
        PHP);

        $this->assertSame(['Mallory', ''], [$drawn[0], $drawn[1]], 'drawn as it said itself');
        $this->assertSame('Bea', $drawn[2], 'what the site made for a member follows the member');
    }

    /** Catches: someone who took a deleted member's handle shown the old member's like as their own, and able to add a second. */
    public function testALikeStoredByAddressBeforeTheAccountExistedIsNotTheNewcomersWhoTookTheHandle(): void
    {
        $post = $this->post();
        $liked = $this->runInSite(<<<PHP
        \$post = \Idno\\Common\\Entity::getByID({$this->literal($post['id'])});
        \$bea = \Idno\\Entities\\User::getByHandle('bea');
        \$bea->created = time() - 100;
        \$bea->save(true);
        \$like = static fn (int \$time): array => ['permalink' => 'x', 'owner_name' => 'Bea', 'owner_url' => \$bea->getURL(), 'owner_image' => '', 'content' => '', 'time' => \$time, 'title' => '', 'made_here' => true];
        \$post->annotations = ['like' => ['older' => \$like(time() - 5000)]];
        \$post->save(true);
        \Idno\\Core\Idno::site()->session()->refreshSessionUser(\$bea);
        \$post = \Idno\\Common\\Entity::getByID({$this->literal($post['id'])});
        return \$post->hasAnnotated('like');
        PHP);

        $this->assertFalse($liked, 'a like from before the account existed is not the account\'s');
    }

    /** Catches: a post's stored attachments rewritten with computed addresses (and the CDN's) when one file is taken off it. */
    public function testTakingOneFileOffAPostLeavesTheOthersAsStored(): void
    {
        $this->addUser('ada');
        $left = $this->runInSite(<<<'PHP'
        $post = new \IdnoPlugins\Photo\Photo();
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->attachments = [['_id' => '0000000000004000800000000000aa01', 'filename' => 'a.png', 'mime-type' => 'image/png'], ['_id' => '0000000000004000800000000000aa02', 'filename' => 'b.png', 'mime-type' => 'image/png']];
        \Idno\Core\Idno::site()->config()->attachment_base_host = 'cdn.example';
        $post->deleteAttachment('0000000000004000800000000000aa01');
        return array_values($post->attachments);
        PHP);

        $this->assertSame([['_id' => '0000000000004000800000000000aa02', 'filename' => 'b.png', 'mime-type' => 'image/png']], $left);
    }

    /** Catches: a member who is gone drawn as an empty link (a parser reads it as the post's own address, and as the author's). */
    public function testACommentOfAMemberWhoIsGoneIsDrawnWithTheirNameAndNoLink(): void
    {
        $post = $this->post();
        $this->beaAnnotates($post['id']);
        $this->runInSite('$bea = \Idno\Entities\User::getByHandle("bea"); $bea->delete(); return true;');

        $page = $this->site()->request('GET', $post['path']);
        $this->assertSame(200, $page->status);
        $this->assertStringContainsString('Bea answers.', $page->body);
        $this->assertStringNotContainsString('href=""', $page->body);
    }
}
