<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * What the home page lists, and the one event (`homepage/types`) a plugin narrows it with, on a site of the test's own with no plugin that listens:
 * core lists every registered content type, a listener may narrow or reorder the list and never add a class that is not a content type, and the
 * WebSub home-feed decision reads the same list.
 */
final class HomepageTypesEventTest extends PrivateSiteTestCase
{
    /**
     * A site owner who never chose sees every content type on the home page, and a plugin's answer is trusted only as far as it narrows: a class that is
     * no content type, an answer that is not a list and an empty list are all ignored. Catches: a plugin (or a bug in one) making the home page empty,
     * or listing a class the site never published through the content types (a follower, an invitation).
     */
    public function testTheHomePageListsEveryContentTypeAndAListenerOnlyNarrowsIt(): void
    {
        $result = $this->runInSite(<<<'PHP'
        $site = \Idno\Core\Idno::site();
        $registered = \Idno\Common\ContentType::getRegisteredClasses();
        $stream = \Idno\Core\Idno::container()->get(\Idno\Http\Controller\Home\HomeStream::class);
        $out = ['registered' => $registered, 'none' => $site->config()->getHomepageContentTypes(), 'stream' => $stream->types(null, null, null)['types']];
        $answer = static function ($value) use ($site) {
            $listener = static function (\Idno\Core\Event $event) use ($value) {
                $event->setResponse($value);
            };
            $site->events()->addListener('homepage/types', $listener);
            $types = $site->config()->getHomepageContentTypes();
            $site->events()->removeListener('homepage/types', $listener);

            return $types;
        };
        $out['narrowed'] = $answer([\IdnoPlugins\Text\Entry::class, \IdnoPlugins\Status\Status::class]);
        $out['unregistered'] = $answer([\IdnoPlugins\Like\Like::class, \Idno\Entities\User::class, 'No\\Such\\Class', 42, \IdnoPlugins\Like\Like::class]);
        $out['empty'] = $answer([]);
        $out['nonsense'] = [$answer('photos'), $answer(null), $answer(false), $answer(['x' => ['y']])];

        return $out;
        PHP);

        $registered = $result['registered'];
        $this->assertContains(\IdnoPlugins\Status\Status::class, $registered);
        $this->assertSame($registered, $result['none'], 'with no plugin the home page lists every content type');
        $this->assertSame($registered, $result['stream'], 'and so does the stream the home page draws');
        $this->assertSame([\IdnoPlugins\Text\Entry::class, \IdnoPlugins\Status\Status::class], $result['narrowed'], 'a listener narrows, in its own order');
        $this->assertSame([\IdnoPlugins\Like\Like::class], $result['unregistered'], 'only registered content types are kept, each once');
        $this->assertSame($registered, $result['empty'], 'an empty list is no choice');
        $this->assertSame([$registered, $registered, $registered, $registered], $result['nonsense'], 'an answer that is not a list of classes is ignored');
    }

    /**
     * The home page of a site that never chose lists a post of every content type: a note, an article and a bookmark all appear. Catches: core
     * listing only some types on the home page when nothing narrows it.
     */
    public function testAPostOfEveryContentTypeIsOnTheHomePage(): void
    {
        $this->registerUser('ada');
        $this->runInSite(<<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        $make = static function (\Idno\Common\Entity $entity, array $fields) use ($ada) {
            foreach ($fields as $name => $value) {
                $entity->$name = $value;
            }
            $entity->setOwner($ada);
            $entity->setAccess('PUBLIC');
            $entity->setPublishStatus('published');
            $entity->save(true);
        };
        $make(new \IdnoPlugins\Status\Status(), ['body' => 'A note for the home page']);
        $make(new \IdnoPlugins\Text\Entry(), ['title' => 'An article for the home page', 'body' => '<p>Body</p>']);
        $make(new \IdnoPlugins\Like\Like(), ['body' => 'https://example.org/bookmarked', 'bookmarkof' => 'https://example.org/bookmarked', 'pageTitle' => 'A bookmark for the home page']);
        return true;
        PHP);

        $page = $this->site()->request('GET', '/')->body;

        $this->assertStringContainsString('A note for the home page', $page);
        $this->assertStringContainsString('An article for the home page', $page);
        $this->assertStringContainsString('example.org/bookmarked', $page);
    }

    /**
     * The WebSub ping a site sends its hub when a post is published names the home page's feed only when the post's type is on the home page, so it follows
     * what a plugin narrowed the list to. Catches: a site that hid notes from its home page still telling the hub that the home page has a new note.
     */
    public function testTheHubIsToldAboutTheHomePageOnlyWhenThePostsTypeIsOnIt(): void
    {
        $hub = $this->baseUrl() . '_test/sink/homepage-types-hub';
        $address = $this->runInSite(str_replace('HUB_ADDRESS', $this->literal($hub), <<<'PHP'
        $site = \Idno\Core\Idno::site();
        $site->config()->hub = HUB_ADDRESS;
        $site->config()->save();
        $note = new \IdnoPlugins\Status\Status();
        $note->body = 'A note';
        $note->setAccess('PUBLIC');
        $note->save(true);
        \Idno\Core\WebSub::publish($note);
        $listener = static function (\Idno\Core\Event $event) {
            $event->setResponse([\IdnoPlugins\Text\Entry::class]);
        };
        $site->events()->addListener('homepage/types', $listener);
        \Idno\Core\WebSub::publish($note);
        $site->events()->removeListener('homepage/types', $listener);

        return $site->config()->getDisplayURL();
        PHP));
        $log = $this->site()->request('GET', '_test/sink/homepage-types-hub/log')->json();

        // saving the note may ping the hub too (the site is synchronous): the last two pings are the ones above
        $this->assertGreaterThanOrEqual(2, count($log), json_encode($log));
        $urls = static function (array $ping): array {
            parse_str((string) base64_decode((string) $ping['body']), $fields);

            return explode(',', (string) ($fields['hub_url'] ?? ''));
        };
        $this->assertContains($address, $urls($log[count($log) - 2]), 'every type is on the home page: the ping names it');
        $this->assertNotContains($address, $urls($log[count($log) - 1]), 'notes are off the home page: the ping does not');
    }
}
