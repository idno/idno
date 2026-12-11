<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the site tells other servers and readers about a record: the identifier it published when the post was made, whatever address the site is
 * served at afterwards.
 */
final class PublishedIdentifiersTest extends PrivateSiteTestCase
{
    /** Catches: a moved site publishing new ids for old posts, which breaks every federated reply and duplicates feed items. */
    public function testAPostKeepsItsPublishedIdWhenTheSiteIsServedAtANewAddress(): void
    {
        $this->addUser('ada');
        $stored = $this->runInSite(<<<'PHP'
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note that keeps its identity';
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->save(true);
        return ['id' => $post->getID(), 'path' => (string) parse_url($post->getURL(), PHP_URL_PATH)];
        PHP);
        // The reference is the saved record's own `uuid`, as the record store returns it (the `db()->getRecord()` row), not what an entity says its id is.
        $stored['uuid'] = $this->runInSite('$record = \Idno\Core\Idno::site()->db()->getRecord(' . $this->literal($stored['id']) . '); return $record["uuid"] ?? null;');
        $this->assertIsString($stored['uuid']);
        $this->assertNotSame('', $stored['uuid']);

        // The extra server serves the same database at an address that differs by port, not host: published ids are stored values, so that is enough.
        $moved = $this->startExtraServer([]);
        $this->assertNotSame($this->baseUrl(), $moved);
        $path = ltrim($stored['path'], '/');
        $client = new HttpSiteClient($moved);
        $activity = $client->request('GET', $path, ['Accept' => 'application/activity+json']);
        $this->assertSame(200, $activity->status, $activity->body);
        $this->assertSame($stored['uuid'], $activity->json()['id'], 'the ActivityPub id');

        $feed = $client->request('GET', 'feed.xml');
        $this->assertSame(200, $feed->status);
        $xml = simplexml_load_string($feed->body);
        $this->assertNotFalse($xml);
        $this->assertSame($stored['uuid'], (string) $xml->channel->item[0]->guid, 'the RSS guid');

        $shell = $client->request('GET', $path . '?_t=json');
        $this->assertSame(200, $shell->status);
        $this->assertSame($stored['uuid'], $shell->json()['object']['uuid'], 'the JSON uuid');
    }

    /** Catches: a moved site linking its own members' comments and its own files to the old address. */
    public function testAMovedSitesOwnCommentsAndAttachmentsPointAtTheCurrentAddress(): void
    {
        $this->addUser('ada');
        $this->addUser('bea');
        $made = $this->runInSite(<<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        $bea = \Idno\Entities\User::getByHandle('bea');
        $old = \Idno\Core\Idno::site()->config()->getURL();
        $tmp = tempnam(sys_get_temp_dir(), 'idno-moved-');
        file_put_contents($tmp, 'a file that goes with the note');
        $file = \Idno\Entities\File::createFromFile($tmp, 'note.txt', 'text/plain', true);
        unlink($tmp);
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note with a file and two comments';
        $post->setOwner($ada);
        $post->setAccess('PUBLIC');
        $post->attachFile($file);
        $post->save(true);
        // a comment Bea made on the post page
        $post->addAnnotation('reply', 'Bea', $bea->getURL(), $bea->getIcon(), 'Made after addresses stopped being stored', null, null, '', ['owner_id' => (string) $bea->getID()], false, true);
        // a comment and a file address stored the way earlier releases stored them: under the address the site had then
        $key = $post->getURL() . '/annotations/' . md5('earlier');
        $annotations = $post->annotations;
        $annotations['reply'][$key] = ['permalink' => $key, 'owner_name' => 'Cy', 'owner_url' => 'https://remote.example/cy', 'owner_image' => '', 'content' => 'Made before', 'time' => time() - 60, 'title' => '', 'made_here' => true];
        $post->annotations = $annotations;
        $attachments = $post->attachments;
        $attachments[0]['url'] = $old . 'file/' . $attachments[0]['_id'] . '/note.txt';
        $post->attachments = $attachments;
        $post->save(true);
        return ['path' => (string) parse_url($post->getURL(), PHP_URL_PATH), 'file' => (string) $attachments[0]['_id'], 'old' => $old];
        PHP);

        $moved = $this->startExtraServer([]);
        $this->assertNotSame($made['old'], $moved);
        $client = new HttpSiteClient($moved);
        $path = ltrim($made['path'], '/');

        $json = $client->request('GET', $path . '?_t=json');
        $this->assertSame(200, $json->status, $json->body);
        $object = $json->json()['object'];
        $this->assertSame($moved . 'file/' . $made['file'] . '/note.txt', $object['attachments'][0]['url'], 'the file is at the current address');
        $replies = array_values($object['annotations']['reply']);
        $this->assertCount(2, $replies);
        foreach ($replies as $reply) {
            $this->assertStringStartsWith($moved . $path . '/annotations/', $reply['permalink'], 'each comment is at the current address of the post');
        }
        $byContent = array_column($replies, null, 'content');
        $this->assertSame($moved . 'profile/bea', $byContent['Made after addresses stopped being stored']['owner_url'], 'its author is the member, at the current address');
        $this->assertSame('https://remote.example/cy', $byContent['Made before']['owner_url'], 'a commenter from another site is as they were');

        $html = $client->request('GET', $path);
        $this->assertSame(200, $html->status);
        $this->assertStringContainsString('href="' . $moved . 'profile/bea"', $html->body);
        $this->assertStringNotContainsString($made['old'] . 'profile/bea', $html->body);
    }
}
