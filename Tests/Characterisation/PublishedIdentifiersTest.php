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
        \Idno\Core\Idno::site()->db()->setIgnoreAccess(true);
        $post = new \IdnoPlugins\Status\Status();
        $post->body = 'A note that keeps its identity';
        $post->setOwner(\Idno\Entities\User::getByHandle('ada'));
        $post->setAccess('PUBLIC');
        $post->save(true);
        return ['uuid' => $post->getUUID(), 'path' => (string) parse_url($post->getURL(), PHP_URL_PATH)];
        PHP);
        $this->assertStringStartsWith($this->baseUrl(), $stored['uuid'], 'a control: the id was made at the first address');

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
}
