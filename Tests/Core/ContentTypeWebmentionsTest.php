<?php

namespace Tests\Core {

    use Idno\Core\Idno;
    use Idno\Core\MentionClient;
    use Idno\Core\Webmention;

    /**
     * Every post type announces itself through the queue (one `webmention/sendall` event, not
     * sends of its own), only when it is public and published, and a post that was never public
     * announces nothing when it is deleted. One link that fails must not stop the others.
     */
    class ContentTypeWebmentionsTest extends \Tests\OutboundHttpTestCase
    {

        private const TARGET_ENDPOINT = 'http://203.0.113.10/endpoint';

        private static int $queued = 0;
        private static bool $counting = false;

        private $previousPage;
        private $previousUser;
        private array $toDelete = [];
        private ?array $requestWas = null;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            Idno::site()->config()->hub = '';
            Idno::site()->events()->addListener('webmention/sendall', function () {
                if (self::$counting) {
                    self::$queued++;
                }
            }, 1000);
        }

        protected function setUp(): void
        {
            parent::setUp();
            $this->useLocalServerAsProxy();
            $this->setMentionClient(false);
            $this->previousPage = Idno::site()->currentPage();
            $this->previousUser = $this->swapUser($this->user());
            self::$queued = 0;
            self::$counting = true;
        }

        protected function tearDown(): void
        {
            if ($this->requestWas !== null) {
                $_REQUEST = $this->requestWas;
                $this->requestWas = null;
            }
            self::$counting = false;
            foreach ($this->toDelete as $entity) {
                $entity->delete();
            }
            $this->toDelete = [];
            $this->swapUser($this->previousUser);
            Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Pages\Homepage());
            Idno::site()->session()->getAndFlushMessages();
            $this->setMentionClient(false);
            parent::tearDown();
        }

        /**
         * The client is made once, with the proxy setting of that moment
         */
        private function setMentionClient($client): void
        {
            (new \ReflectionProperty(Webmention::class, 'mentionClient'))->setValue(null, $client);
        }

        private function link(): string
        {
            return 'http://203.0.113.10/advertise?endpoint=' . rawurlencode(self::TARGET_ENDPOINT);
        }

        /**
         * @return int the number of webmentions the local server received
         */
        private function sent(): int
        {
            return count(array_filter(static::$server->requests(), fn($r) => $r === 'POST ' . self::TARGET_ENDPOINT));
        }

        public static function typeProvider(): array
        {
            $body = fn() => 'Reading http://203.0.113.10/advertise?endpoint=' . rawurlencode(self::TARGET_ENDPOINT);

            return [
                'status'  => [\IdnoPlugins\Status\Status::class, fn() => ['body' => $body()], true],
                'article' => [\IdnoPlugins\Text\Entry::class, fn() => ['title' => 'T', 'body' => $body()], true],
                'bookmark' => [\IdnoPlugins\Like\Like::class, fn() => ['title' => 'T', 'body' => 'http://203.0.113.10/advertise?endpoint=' . rawurlencode(self::TARGET_ENDPOINT)], true],
                'event'   => [\IdnoPlugins\Event\Event::class, fn() => ['title' => 'T', 'body' => $body()], true],
                'check-in' => [\IdnoPlugins\Checkin\Checkin::class, fn() => ['lat' => '51.5', 'long' => '-0.1', 'placename' => 'Somewhere', 'body' => $body()], true],
                'video'   => [\IdnoPlugins\Video\Video::class, fn() => ['video' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => 'T', 'body' => $body()], true],
                // An RSVP has no draft
                'rsvp'    => [\IdnoPlugins\Event\RSVP::class, fn() => ['rsvp' => 'yes', 'inreplyto' => 'http://203.0.113.10/advertise?endpoint=' . rawurlencode(self::TARGET_ENDPOINT), 'body' => $body()], false],
            ];
        }

        private function save(string $class, array $input)
        {
            // Read from the request, as a form is: inputs that have a default (publish_status) are not
            // taken from a page's own data
            $this->requestWas ??= $_REQUEST;
            $_REQUEST = $input;
            Idno::site()->setCurrentPage(new \Idno\Pages\Homepage());

            $entity = new $class();
            $saved = $entity->saveDataFromInput();
            Idno::site()->session()->getAndFlushMessages();
            if ($entity->_id) {
                $this->toDelete[] = $entity;
            }
            $this->assertTrue($saved, 'Control: the post was saved.');

            return $entity;
        }

        /**
         * @dataProvider typeProvider
         */
        public function testAPublicPostIsAnnouncedByOneQueuedEventThatSendsWhenItRuns($class, $input)
        {
            $this->save($class, $input() + ['access' => 'PUBLIC']);

            $this->assertSame(1, self::$queued, 'A save queues one webmention event, whatever the number of links.');
            $this->assertSame(1, $this->sent(), 'The event, once it runs, sends the webmention.');
        }

        /**
         * @dataProvider typeProvider
         */
        public function testAPostThatIsNotPublicAndPublishedAnnouncesNothing($class, $input, $hasDraft)
        {
            $this->save($class, $input() + ['access' => 'SITE']);
            $this->assertSame(0, self::$queued, 'A post only the site may see is not announced.');

            if ($hasDraft) {
                $this->save($class, $input() + ['access' => 'PUBLIC', 'publish_status' => 'draft']);
                $this->assertSame(0, self::$queued, 'A draft is not announced.');
            }
            $this->assertSame([], static::$server->requests());
        }

        /**
         * @dataProvider typeProvider
         */
        public function testDeletingAPublicPostTellsTheLinkedPageAndDeletingADraftDoesNot($class, $input, $hasDraft)
        {
            $post = $this->save($class, $input() + ['access' => 'PUBLIC']);
            static::$server->reset();
            self::$queued = 0;
            $this->toDelete = array_values(array_filter($this->toDelete, fn($e) => $e !== $post));
            $post->delete();
            $this->assertSame(1, $this->sent(), 'Deleting a published post announces its removal.');

            if (!$hasDraft) {
                return;
            }
            $draft = $this->save($class, $input() + ['access' => 'PUBLIC', 'publish_status' => 'draft']);
            static::$server->reset();
            $this->toDelete = array_values(array_filter($this->toDelete, fn($e) => $e !== $draft));
            $draft->delete();
            $this->assertSame([], static::$server->requests(), 'A draft was never public: deleting it announces its address to nobody.');
        }

        /**
         * Nothing is queued when the request asks for no webmentions
         */
        public function testNomentionInputQueuesNothing()
        {
            $this->save(\IdnoPlugins\Status\Status::class, ['body' => 'Hi ' . $this->link(), 'access' => 'PUBLIC', 'nomention' => '1']);
            $this->assertSame(0, self::$queued);
            $this->assertSame([], static::$server->requests());
        }

        /**
         * A link whose delivery throws must not stop the links after it
         */
        public function testOneFailingLinkDoesNotStopTheOthers()
        {
            $client = new class extends MentionClient {
                public array $sentTo = [];

                public function sendFirstSupportedMention($source, $target)
                {
                    if (str_contains($target, 'broken')) {
                        throw new \RuntimeException('boom');
                    }
                    $this->sentTo[] = $target;

                    return 'webmention';
                }
            };
            $this->setMentionClient($client);

            $text = '<a href="http://203.0.113.10/first">a</a> <a href="http://203.0.113.10/broken">b</a> <a href="http://203.0.113.10/last">c</a>';
            $count = Webmention::pingMentions(Idno::site()->config()->getDisplayURL() . 'a-post', $text);

            $this->assertSame(2, $count);
            $this->assertSame(['http://203.0.113.10/first', 'http://203.0.113.10/last'], $client->sentTo);
        }
    }

}
