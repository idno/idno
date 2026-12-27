<?php

declare(strict_types=1);

namespace IdnoPlugins\ActivityPub\Tests;

use Idno\Common\Entity;
use IdnoPlugins\ActivityPub\ActivityBuilder;
use Tests\Support\PrivateSiteTestCase;

/**
 * What other servers are told of each kind of post. A content type decides how it is drawn for them (`Entity::asActivityPubObject()`): an audio post
 * carries its file, a photo its picture and description, an event its time, and a record that is not a post, or a page of the site, is not announced
 * at all. Whatever a type does, the object is by the post's author, is addressed as the post is, and holds no script.
 *
 * The site is shared: alice's posts are written once and only read.
 */
final class PostObjectTest extends PrivateSiteTestCase
{
    protected const SHARED_SITE = true;

    private const ACCEPT = 'application/activity+json, application/ld+json';

    /** @var array<string, array<string, mixed>> what seedSharedSite() made, by class: the posts' public ids and whether the site announces each */
    private static array $made = [];

    /** Writes alice's posts of each kind, and the link previews, once for the whole class, and keeps their public ids and whether each is announced. */
    protected function seedSharedSite(): void
    {
        $this->registerUser('alice');
        $code = <<<'PHP'
        $owner = \Idno\Entities\User::getByHandle('alice');
        $made = [];
        $save = function (string $name, \Idno\Common\Entity $entity, array $fields, int $age = 1000) use ($owner, &$made) {
            foreach ($fields as $key => $value) {
                $entity->$key = $value;
            }
            $entity->setOwner($owner);
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('published');
            $entity->created = time() - $age;
            if (!($entity instanceof \Idno\Entities\UnfurledUrl)) {
                $entity->setSlugResilient($name . ' post');
            }
            if (!$entity->save(true)) {
                throw new \RuntimeException('not saved: ' . $name);
            }
            $made[$name] = ['id' => basename($entity->publicId()), 'public' => $entity->publicId(), 'federated' => \IdnoPlugins\ActivityPub\ActivityBuilder::isFederated($entity)];
        };

        $save('audio', new \IdnoPlugins\Media\Media(), [
            'title' => 'Morning song',
            'body' => '<p>Recorded on the porch</p>',
            'media_type' => 'audio/mpeg',
            'attachments' => [['_id' => 'abc123', 'mime-type' => 'audio/mpeg', 'length' => 10, 'filename' => 'song.mp3']],
        ]);
        $save('photo', new \IdnoPlugins\Photo\Photo(), [
            'title' => 'The hill',
            'body' => '<p>A green hill under <em>grey</em> cloud</p>',
            'attachments' => [['_id' => 'def456', 'mime-type' => 'image/jpeg', 'length' => 10, 'filename' => 'hill.jpg', 'alt' => 'A green hill under grey cloud']],
        ]);
        $save('event', new \IdnoPlugins\Event\Event(), [
            'title' => 'Garden party',
            'body' => '<p>Bring a chair</p>',
            'starttime' => '2031-06-14 15:00',
            'timezone' => 'Europe/London',
            'location' => 'The garden',
        ]);
        $save('article', new \IdnoPlugins\Text\Entry(), ['title' => 'On gardens', 'body' => '<p>Gardens are good.</p>']);
        $save('static', new \IdnoPlugins\StaticPages\StaticPage(), ['title' => 'About', 'body' => '<p>About this site</p>']);
        // A summary that is not text makes the event's own method fail (the rig turns the PHP warning into an exception)
        $save('faulty', new \IdnoPlugins\Event\Event(), ['title' => 'Faulty party', 'body' => '<p>Never sent</p>', 'starttime' => '2031-07-01 15:00', 'summary' => ['not', 'text']]);
        $save('script', new \IdnoPlugins\Status\Status(), [
            'body' => '<p>Hello #garden <a href="https://example.com/page" onclick="steal()">a link</a></p><script>alert(1)</script>',
        ]);
        // Link previews are records of the site, owned by the member who made them and public: not posts
        for ($i = 0; $i < 20; $i++) {
            $save('preview' . $i, new \Idno\Entities\UnfurledUrl(), ['source_url' => 'https://example.com/' . $i, 'title' => 'Preview ' . $i], 0);
        }

        return $made;
        PHP;
        self::$made[static::class] = $this->runInSite($code);
    }

    /**
     * One post the seeding made.
     *
     * @param string $name Which post: the key it was saved under (audio, photo, event, article, static, faulty, script or preview0 to preview19).
     *
     * @return array<string, mixed> Its public id, its public address and whether the site announces it.
     */
    private function made(string $name): array
    {
        $made = self::$made[static::class] ?? null;
        $this->assertIsArray($made, 'the site was seeded');
        $this->assertArrayHasKey($name, $made);

        return $made[$name];
    }

    /**
     * Fetches a post the way another server does, asking for the ActivityPub form.
     *
     * @param string $name Which post: the key it was saved under.
     *
     * @return array<string, mixed> The object other servers get at the post's address.
     */
    private function objectOf(string $name): array
    {
        $answer = $this->site()->request('GET', '/view/' . $this->made($name)['id'], ['Accept' => self::ACCEPT]);
        $this->assertSame(200, $answer->status, $name . ': ' . substr($answer->body, 0, 300));

        return $answer->json();
    }

    /**
     * Fetches one page of alice's outbox.
     *
     * @param int $page Which page of the collection, counting from 1.
     *
     * @return list<array<string, mixed>> The items of that page of alice's outbox.
     */
    private function outboxPage(int $page): array
    {
        $answer = $this->site()->request('GET', '/actor/alice/outbox?page=' . $page, ['Accept' => self::ACCEPT]);
        $this->assertSame(200, $answer->status);

        return $answer->json();
    }

    // An audio post went out as an empty note: its title and its file were not in it.
    public function testAnAudioPostGoesOutWithItsTitleAndItsFile(): void
    {
        $object = $this->objectOf('audio');
        $this->assertSame('Note', $object['type']);
        $this->assertStringContainsString('Morning song', $object['content']);
        $this->assertStringContainsString('Recorded on the porch', $object['content']);
        $this->assertCount(1, $object['attachment']);
        $this->assertSame('Audio', $object['attachment'][0]['type']);
        $this->assertSame('audio/mpeg', $object['attachment'][0]['mediaType']);
        $this->assertStringEndsWith('/file/abc123/song.mp3', $object['attachment'][0]['url']);
        $this->assertSame('Morning song', $object['attachment'][0]['name']);
    }

    // A photo went out with its title only: the description a reader would want, and the alt text of the picture, were missing.
    public function testAPhotoGoesOutWithItsDescriptionAndItsPictureWithItsAltText(): void
    {
        $object = $this->objectOf('photo');
        $this->assertStringContainsString('The hill', $object['content']);
        $this->assertStringContainsString('A green hill under', $object['content']);
        $this->assertCount(1, $object['attachment']);
        $this->assertSame('Image', $object['attachment'][0]['type']);
        $this->assertSame('image/jpeg', $object['attachment'][0]['mediaType']);
        $this->assertStringEndsWith('/file/def456/hill.jpg', $object['attachment'][0]['url']);
        $this->assertSame('A green hill under grey cloud', $object['attachment'][0]['name']);
    }

    // An event was a note with its body: other servers could not show it as an event, with a start time.
    public function testAnEventCarriesItsNameAndItsStartTime(): void
    {
        $object = $this->objectOf('event');
        $this->assertSame('Event', $object['type']);
        $this->assertSame('Garden party', $object['name']);
        $this->assertSame('2031-06-14T15:00:00+01:00', $object['startTime']);
        $this->assertSame(['type' => 'Place', 'name' => 'The garden'], $object['location']);
        $this->assertStringContainsString('Bring a chair', $object['content']);
    }

    // A static page went out as an article: a page of the site is not a post, so no server is told of it, and the outbox does not list it.
    public function testAStaticPageIsNotFederatedAndAnArticleIs(): void
    {
        $this->assertFalse($this->made('static')['federated']);
        $this->assertTrue($this->made('article')['federated']);

        $outbox = json_encode($this->outboxPage(2), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString($this->made('article')['public'], $outbox);
        $this->assertStringNotContainsString($this->made('static')['public'], $outbox);

        $answer = $this->site()->request('GET', '/view/' . $this->made('static')['id'], ['Accept' => self::ACCEPT]);
        $this->assertSame(406, $answer->status);
    }

    // A content type whose method for other servers throws made one post a 500 on the outbox page.
    public function testAContentTypeThatFailsGivingItsObjectIsNotFederatedAndBreaksNothing(): void
    {
        $this->assertFalse($this->made('faulty')['federated']);

        $outbox = json_encode($this->outboxPage(2), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString($this->made('article')['public'], $outbox, 'the outbox still answers, with the other posts');
        $this->assertStringNotContainsString($this->made('faulty')['public'], $outbox);
    }

    // A link preview the member's page made was listed in the outbox as a post, and a page of records with no post in it ended the collection early.
    public function testRecordsThatAreNotPostsAreNotInTheOutboxAndTheCollectionGoesOn(): void
    {
        $first = $this->outboxPage(1);
        $this->assertSame([], $first['orderedItems'], 'the twenty newest records are link previews: none is listed');
        $this->assertArrayHasKey('next', $first, 'the posts are on the next page');

        $second = $this->outboxPage(2);
        $listed = array_map(static fn (array $activity): string => (string) $activity['object']['id'], $second['orderedItems']);
        $this->assertContains($this->made('article')['public'], $listed);
        $this->assertContains($this->made('audio')['public'], $listed);
        $this->assertNotContains($this->made('static')['public'], $listed);
        foreach ($listed as $id) {
            foreach (range(0, 19) as $i) {
                $this->assertNotSame($this->made('preview' . $i)['public'], $id);
            }
        }
    }

    // A body stored with a script or an inline handler went out as it was stored.
    public function testWhatIsStoredAsAScriptOrAHandlerDoesNotGoOut(): void
    {
        $object = $this->objectOf('script');
        $this->assertStringNotContainsString('<script', $object['content']);
        $this->assertStringNotContainsString('alert(1)', $object['content']);
        $this->assertStringNotContainsString('onclick', $object['content']);
        $this->assertStringContainsString('href="https://example.com/page"', $object['content']);
        $this->assertStringContainsString('a link', $object['content']);
        $this->assertStringContainsString('#', $object['content'], 'the hashtag is a link still');
        $this->assertStringContainsString('garden', $object['content']);
    }

    // A content type from another author may change the object, but not who the post is by or who it goes to.
    public function testAThirdPartyTypeIsSentAsItSaysButCannotChangeWhoItIsByOrFor(): void
    {
        $entity = new class () extends Entity {
            /**
             * The type of object the post is drawn as.
             *
             * @return string The object type name.
             */
            public function getActivityStreamsObjectType()
            {
                return 'recipe';
            }

            /**
             * The post's fixed public address.
             *
             * @return string Always the same address.
             */
            public function publicId(): string
            {
                return 'https://example.com/view/9';
            }

            /**
             * The post's fixed permalink.
             *
             * @return string Always the same address.
             */
            public function getURL()
            {
                return 'https://example.com/2024/stew';
            }

            /**
             * The post has no owner.
             *
             * @return null Always null.
             */
            public function getOwner()
            {
                return null;
            }

            /**
             * The address of the author's actor.
             *
             * @return string Always the same actor address.
             */
            public function getActivityPubActorID()
            {
                return 'https://example.com/actor/ada';
            }

            /**
             * The post's rendered content.
             *
             * @return string Always the same short paragraph.
             */
            public function getFormattedContent()
            {
                return '<p>plain</p>';
            }

            /**
             * The post is public.
             *
             * @return bool Always true.
             */
            public function isPublic()
            {
                return true;
            }

            /**
             * The post has no hashtags.
             *
             * @return array Always empty.
             */
            public function getHashTagObjects()
            {
                return [];
            }

            /**
             * The post has no attachments.
             *
             * @return array Always empty.
             */
            public function getFormattedAttachments()
            {
                return [];
            }

            /**
             * The post is not a reply.
             *
             * @return bool Always false.
             */
            public function isReply()
            {
                return false;
            }

            /** Draws the post as a different object and tries to name another author and other recipients, which the builder must ignore. */
            public function asActivityPubObject(array $object): ?array
            {
                $object['type'] = 'Note';
                $object['content'] = '<p>Stew: onions, water</p>';
                $object['ingredients'] = ['onions', 'water'];
                $object['attributedTo'] = 'https://elsewhere.example/actor/mallory';
                $object['to'] = ['https://elsewhere.example/actor/mallory'];
                $object['cc'] = [];
                $object['id'] = 'https://elsewhere.example/view/1';

                return $object;
            }
        };
        $entity->created = 1700000000;

        $object = ActivityBuilder::buildObject($entity);
        $this->assertNotNull($object);
        $this->assertSame('<p>Stew: onions, water</p>', $object['content']);
        $this->assertSame(['onions', 'water'], $object['ingredients']);
        $this->assertSame('https://example.com/actor/ada', $object['attributedTo']);
        $this->assertSame(['https://www.w3.org/ns/activitystreams#Public'], $object['to']);
        $this->assertSame('https://example.com/view/9', $object['id']);
    }
}
