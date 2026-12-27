<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\WebSub;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Http\Controller\WebSub\Subscriptions;
use Idno\Http\Controller\WebSub\WebSubCallbacks;
use Idno\Http\Page\DrawnPage;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageDrawer;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SitePage;
use Idno\Templating\TemplateTranslation;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The WebSub callback on doubles of what it asks the site and a real renderer over a double of the drawing: every branch of a verification and of a
 * delivery, the list a verification leaves, and what a delivery triggers.
 */
final class WebSubCallbacksTest extends TestCase
{
    private const UUID = 'https://example.com/view/ada';

    private const ID = '00000000-0000-4000-8000-000000000001';

    private const TOPIC = 'https://ada.example/feed';

    private const NOW = 1_800_000_000;

    /** @var array<string, User> the members, by id */
    public array $users = [];

    /** @var array<string, Entity> the entities that are no members, by id */
    public array $entities = [];

    public \stdClass $pending;

    /** @var list<\stdClass> every list saved */
    public array $saved = [];

    /** @var list<array{string, array<string, mixed>}> every event triggered */
    public array $triggered = [];

    /** @var list<string> */
    public array $logged = [];

    public int $limit = 1000;

    public string $topic = self::TOPIC;

    public bool $subscribed = true;

    public string $secret = '';

    public bool $secretExpected = false;

    public int $now = self::NOW;

    private WebSubCallbacks $callbacks;

    /** Resets the doubles and builds the callback controller over them. */
    protected function setUp(): void
    {
        $this->users = ['bob' => $this->user('bob-uuid', 'bob'), self::ID => $this->user(self::UUID, self::ID)];
        $this->entities = [];
        $this->pending = new \stdClass();
        $this->saved = [];
        $this->triggered = [];
        $this->logged = [];
        $this->limit = 1000;
        $this->topic = self::TOPIC;
        $this->subscribed = true;
        $this->secret = '';
        $this->secretExpected = false;
        $this->now = self::NOW;
        $test = $this;
        $subscriptions = new class($test) implements Subscriptions {
            /** Takes the test whose doubles it answers from. */
            public function __construct(private readonly WebSubCallbacksTest $test)
            {
            }

            /** The member with the id, or null when the test has none. */
            public function user(string $id): ?User
            {
                return $this->test->users[$id] ?? null;
            }

            /** The entity with the id, a member or another, or null when the test has none. */
            public function entity(string $id): ?Entity
            {
                return $this->test->users[$id] ?? $this->test->entities[$id] ?? null;
            }

            /** The test's pending subscription changes. */
            public function pending(User $subscriber): \stdClass
            {
                return $this->test->pending;
            }

            /** Records a copy of the saved changes. */
            public function savePending(User $subscriber, \stdClass $pending): void
            {
                $this->test->saved[] = clone $pending;
            }

            /** Records the event and its data. */
            public function trigger(string $event, array $data): void
            {
                $this->test->triggered[] = [$event, $data];
            }

            /** The topic the test set. */
            public function topic(Entity $subscription): string
            {
                return $this->test->topic;
            }

            /** Whether the test set the member as subscribed. */
            public function isSubscribed(User $subscriber, User $subscription): bool
            {
                return $this->test->subscribed;
            }

            /** The secret the test set. */
            public function secret(User $subscriber, User $subscription): string
            {
                return $this->test->secret;
            }

            /** Whether the test set the subscription as expecting a secret. */
            public function expectsSecret(User $subscription): bool
            {
                return $this->test->secretExpected;
            }

            /** The time the test set. */
            public function now(): int
            {
                return $this->test->now;
            }

            /** The largest body the test set. */
            public function maxBody(): int
            {
                return $this->test->limit;
            }

            /** Records the logged message. */
            public function log(string $message): void
            {
                $this->test->logged[] = $message;
            }
        };
        $translation = new class implements TemplateTranslation {
            /** The English rule, the count alone when no values are given. */
            public function plural(string $singular, string $plural, int $count, array $subs = []): string
            {
                return vsprintf($count === 1 || $count === -1 ? $singular : $plural, $subs === [] ? [$count] : $subs);
            }

            /** The locale the page is drawn in. */
            public function locale(): string
            {
                return 'en_US';
            }

            /** The text unchanged, as in English. */
            public function translate(string $text, array $subs = []): string
            {
                return $text;
            }
        };
        $this->callbacks = new WebSubCallbacks($subscriptions, new PageRenderer(new WebSubDrawerDouble(), $translation));
    }

    /**
     * A member whose uuid and id are the given values, with no other state.
     *
     * @param string $uuid the member's uuid
     * @param string $id the member's record id
     * @return User the double
     */
    private function user(string $uuid, string $id): User
    {
        $user = $this->getMockBuilder(User::class)->disableOriginalConstructor()->onlyMethods(['getUUID', 'getID'])->getMock();
        $user->method('getUUID')->willReturn($uuid);
        $user->method('getID')->willReturn($id);

        return $user;
    }

    /**
     * A page context for a request to the callback address.
     *
     * @param array<string, string> $query the query values
     * @param string $method the request method
     * @param string $body the request body
     */
    private function context(array $query = [], string $method = 'GET', string $body = ''): PageContext
    {
        return new PageContext(Request::create('/pubsub/callback/bob/ada', $method, $query, [], [], [], $body), new SitePage('Idno\Pages\WebSub\Callback', methods: ['GET', 'POST'], formTokenReplacedBy: 'a test'));
    }

    /**
     * Ask the callback to verify a hub's request.
     *
     * @param array<string, mixed> $query the hub's request; the topic of the subscription is added unless it is given
     * @param bool $consume false for a HEAD request, which is answered as a GET is and removes nothing from the pending list
     */
    private function verify(array $query, bool $consume = true): Response
    {
        return $this->callbacks->verify($this->context($query + ['hub_topic' => self::TOPIC]), 'bob', self::ID, $consume);
    }

    /**
     * Make the subscription changes the site holds pending: the ids a subscribe is waiting on and, when given, those an unsubscribe is.
     *
     * @param list<string>|null $subscribe the ids pending a subscribe; none when null
     * @param list<string>|null $unsubscribe the ids pending an unsubscribe; none when null
     */
    private function pend(?array $subscribe, ?array $unsubscribe = null): void
    {
        $this->pending = new \stdClass();
        if ($subscribe !== null) {
            $this->pending->subscribe = $subscribe;
        }
        if ($unsubscribe !== null) {
            $this->pending->unsubscribe = $unsubscribe;
        }
    }

    /**
     * The signature header value for a body: the hash method, then the HMAC of the body.
     *
     * @param string $body the delivered body
     * @param string $method the hash method, such as `sha256`
     * @param string|null $secret the key to sign with; the test's secret when null
     * @return string the header value
     */
    private function signed(string $body, string $method = 'sha256', ?string $secret = null): string
    {
        return $method . '=' . hash_hmac($method, $body, $secret ?? $this->secret);
    }

    /**
     * Deliver a body to the callback as a hub would.
     *
     * @param string $body the body of the delivery
     * @param array<string, string> $headers the request headers to set, such as the signature
     */
    private function deliver(string $body, array $headers = []): Response
    {
        $request = Request::create('/pubsub/callback/bob/ada', 'POST', [], [], [], [], $body);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $this->callbacks->distribute(new PageContext($request, new SitePage('Idno\Pages\WebSub\Callback', methods: ['GET', 'POST'], formTokenReplacedBy: 'a test')), 'bob', self::ID);
    }

    public function testAPendingSubscriptionIsVerifiedWithThePlainTextChallenge(): void
    {
        $this->pend([self::ID]);

        $response = $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('abc', $response->getContent());
        $this->assertSame('text/plain; charset=utf-8', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    public function testTheChallengeIsNeverMarkup(): void
    {
        $this->pend([self::ID]);

        $response = $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => '<script>alert(1)</script>']);

        $this->assertSame('<script>alert(1)</script>', $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
    }

    public function testTheDottedSpellingOfTheFieldsIsRead(): void
    {
        $this->pend([self::ID]);
        $context = $this->context();
        $context->setInput('hub.mode', 'subscribe');
        $context->setInput('hub.challenge', 'dotted');
        $context->setInput('hub.topic', self::TOPIC);

        $this->assertSame('dotted', $this->callbacks->verify($context, 'bob', self::ID)->getContent());
    }

    public function testTheVerifiedSubscriptionLeavesThePendingListAndTheListKeepsItsShape(): void
    {
        $this->pend([self::ID, 'another-uuid'], [self::ID]);

        $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc']);

        $this->assertCount(1, $this->saved);
        $this->assertSame(['subscribe' => ['another-uuid'], 'unsubscribe' => [self::ID]], get_object_vars($this->saved[0]));
        $this->assertInstanceOf(\stdClass::class, $this->saved[0]);
    }

    public function testASubscriptionPendingByIdIsVerified(): void
    {
        $this->pend([self::ID]);

        $this->assertSame(200, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());
        $this->assertSame([], $this->saved[0]->subscribe);
    }

    public function testAnUnsubscriptionPendingByIdIsVerified(): void
    {
        $this->pend([self::ID], [self::ID]);

        $response = $this->verify(['hub_mode' => 'unsubscribe', 'hub_challenge' => 'bye']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('bye', $response->getContent());
        $this->assertSame(['subscribe' => [self::ID], 'unsubscribe' => []], get_object_vars($this->saved[0]));
    }

    public function testASubscriptionPendingForTheOtherModeIsNotVerified(): void
    {
        $this->pend([self::ID], []);

        $this->assertSame(403, $this->verify(['hub_mode' => 'unsubscribe', 'hub_challenge' => 'abc'])->getStatusCode());
        $this->assertSame([], $this->saved);
    }

    /**
     * Cases of requests that are not a verification: no mode, another mode, a mode that is not text, and nothing.
     *
     * @return array<string, array{0: array<string, mixed>}> the case's name and the query
     */
    public static function requestsThatAreNotVerified(): array
    {
        return [
            'no mode' => [['hub_challenge' => 'abc']],
            'another mode' => [['hub_mode' => 'denied', 'hub_challenge' => 'abc']],
            'a mode that is not text' => [['hub_mode' => ['subscribe'], 'hub_challenge' => 'abc']],
            'nothing' => [[]],
        ];
    }

    /**
     * @dataProvider requestsThatAreNotVerified
     *
     * @param array<string, mixed> $query the request's query values
     */
    public function testARequestThatIsNotAVerificationIsDeniedAndChangesNothing(array $query): void
    {
        $this->pend([self::ID], [self::ID]);

        $response = $this->verify($query);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([], $this->saved);
        $this->assertStringNotContainsString('abc', (string) $response->getContent());
    }

    public function testNothingPendingIsDenied(): void
    {
        $this->pend([], []);
        $this->assertSame(403, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());

        $this->pending = new \stdClass();
        $this->assertSame(403, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());

        $this->pending = new \stdClass();
        $this->pending->subscribe = 'not a list';
        $this->assertSame(403, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());
        $this->assertSame([], $this->saved);
    }

    public function testTheSubscriptionOfAnotherUserIsNotVerified(): void
    {
        $this->pend(['somebody-else']);

        $this->assertSame(403, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());
    }

    public function testAnUnknownSubscriberOrSubscriptionIsGone(): void
    {
        $this->pend([self::ID]);
        $query = ['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'];

        $this->assertSame(410, $this->callbacks->verify($this->context($query), 'nobody', self::ID)->getStatusCode());
        $this->assertSame(410, $this->callbacks->verify($this->context($query), 'bob', 'nothing')->getStatusCode());
        $this->assertSame([], $this->saved);
    }

    public function testASubscriberThatIsNoMemberIsGone(): void
    {
        $this->entities['post'] = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
        $this->pend([self::ID]);

        $this->assertSame(410, $this->callbacks->verify($this->context(['hub_mode' => 'subscribe']), 'post', self::ID)->getStatusCode());
    }

    public function testTheLogHoldsNothingThatIsNotPrintableAndIsCut(): void
    {
        $this->pend([]);

        $this->verify(['hub_mode' => "subscribe\r\nforged: line\x00" . str_repeat('a', 500), 'hub_challenge' => 'abc']);

        $this->assertNotSame([], $this->logged);
        foreach ($this->logged as $line) {
            $this->assertMatchesRegularExpression('/\A[\x20-\x7e]*\z/', $line);
            $this->assertLessThan(200, strlen($line));
        }
    }

    public function testDistributionTriggersReceivedNotPing(): void
    {
        $response = $this->callbacks->distribute($this->context([], 'POST', "  <feed/>\n"), 'bob', self::ID);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('', $response->getContent());
        $this->assertCount(1, $this->triggered);
        [$event, $data] = $this->triggered[0];
        $this->assertSame('websub/received', $event);
        $this->assertSame(['subscriber', 'subscription', 'data'], array_keys($data));
        $this->assertSame($this->users['bob'], $data['subscriber']);
        $this->assertSame($this->users[self::ID], $data['subscription']);
        $this->assertSame('<feed/>', $data['data']);
    }

    public function testADeliveryWithNoBodyIsDeliveredEmpty(): void
    {
        $this->callbacks->distribute($this->context([], 'POST'), 'bob', self::ID);

        $this->assertSame('', $this->triggered[0][1]['data']);
    }

    public function testADeliveryToUnknownAddressesIsGoneAndTriggersNothing(): void
    {
        $this->assertSame(410, $this->callbacks->distribute($this->context([], 'POST', 'x'), 'nobody', self::ID)->getStatusCode());
        $this->assertSame(410, $this->callbacks->distribute($this->context([], 'POST', 'x'), 'bob', 'nothing')->getStatusCode());
        $this->entities['post'] = $this->getMockBuilder(Entity::class)->disableOriginalConstructor()->getMock();
        $this->assertSame(410, $this->callbacks->distribute($this->context([], 'POST', 'x'), 'bob', 'post')->getStatusCode());
        $this->assertSame([], $this->triggered);
    }

    public function testABodyOverTheLimitIsRefusedAndHandedToNobody(): void
    {
        $this->limit = 10;

        $this->assertSame(200, $this->callbacks->distribute($this->context([], 'POST', str_repeat('a', 10)), 'bob', self::ID)->getStatusCode());
        $this->assertSame(413, $this->callbacks->distribute($this->context([], 'POST', str_repeat('a', 11)), 'bob', self::ID)->getStatusCode());
        $this->assertCount(1, $this->triggered);
    }

    public function testADeliveryNeverTriggersTheEventTheSitesOwnHubIsPingedWith(): void
    {
        $this->callbacks->distribute($this->context([], 'POST', 'x'), 'bob', self::ID);

        $this->assertNotContains('websub/ping', array_column($this->triggered, 0));
    }

    public function testTheTopicMustBeTheSubscriptionsOwnForBothModes(): void
    {
        foreach (['subscribe', 'unsubscribe'] as $mode) {
            $this->pend([self::ID], [self::ID]);
            $this->saved = [];

            $wrong = $this->callbacks->verify($this->context(['hub_mode' => $mode, 'hub_challenge' => 'abc', 'hub_topic' => 'https://elsewhere.example/feed']), 'bob', self::ID);
            $missing = $this->callbacks->verify($this->context(['hub_mode' => $mode, 'hub_challenge' => 'abc']), 'bob', self::ID);
            $array = $this->callbacks->verify($this->context(['hub_mode' => $mode, 'hub_challenge' => 'abc', 'hub_topic' => [self::TOPIC]]), 'bob', self::ID);

            foreach ([$wrong, $missing, $array] as $response) {
                $this->assertSame(403, $response->getStatusCode(), $mode);
                $this->assertStringNotContainsString('abc', (string) $response->getContent());
            }
            $this->assertSame([], $this->saved, $mode . ': the entry is untouched');
            $this->assertSame(200, $this->verify(['hub_mode' => $mode, 'hub_challenge' => 'abc'])->getStatusCode(), $mode . ': the right topic');
        }
    }

    public function testASubscriptionThatHasNoTopicIsNeverVerified(): void
    {
        $this->topic = '';
        $this->pend([self::ID]);

        $this->assertSame(403, $this->callbacks->verify($this->context(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc', 'hub_topic' => '']), 'bob', self::ID)->getStatusCode());
        $this->assertSame(403, $this->callbacks->verify($this->context(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc']), 'bob', self::ID)->getStatusCode());
    }

    public function testAHeadRequestAnswersAsAGetDoesAndConsumesNothing(): void
    {
        $this->pend([self::ID]);

        $response = $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'], false);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->saved);
        $this->assertSame([self::ID], $this->pending->subscribe);
    }

    public function testAnEntryThatHasExpiredIsNotVerified(): void
    {
        $this->pending = new \stdClass();
        \Idno\Http\Controller\WebSub\PendingList::add($this->pending, 'subscribe', self::ID, self::NOW);
        $this->now = self::NOW + \Idno\Http\Controller\WebSub\PendingList::LEASE_SECONDS + 1;

        $this->assertSame(403, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());
        $this->assertSame([], $this->saved);

        $this->now = self::NOW + 60;
        $this->assertSame(200, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => 'abc'])->getStatusCode());
    }

    public function testAChallengeLongerThanTheCapIsRefused(): void
    {
        $this->pend([self::ID]);

        $this->assertSame(200, $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => str_repeat('a', WebSubCallbacks::MAX_CHALLENGE)])->getStatusCode());
        $this->pend([self::ID]);
        $over = $this->verify(['hub_mode' => 'subscribe', 'hub_challenge' => str_repeat('a', WebSubCallbacks::MAX_CHALLENGE + 1)]);
        $this->assertSame(403, $over->getStatusCode());
        $this->assertSame([self::ID], $this->pending->subscribe);
    }

    public function testADeliveryIsAcceptedOnlyForARealSubscription(): void
    {
        $this->subscribed = false;

        $response = $this->deliver('<feed/>');

        $this->assertSame(410, $response->getStatusCode());
        $this->assertSame([], $this->triggered);
    }

    public function testASubscriberThatPostsToItselfIsRefusedByTheSameRule(): void
    {
        $this->subscribed = false;

        $this->assertSame(410, $this->callbacks->distribute($this->context([], 'POST', 'x'), 'bob', 'bob')->getStatusCode());
        $this->assertSame([], $this->triggered);
    }

    public function testARefusedDeliveryReadsNoBody(): void
    {
        $this->subscribed = false;
        $this->limit = 1;

        $this->assertSame(410, $this->deliver(str_repeat('a', 1000))->getStatusCode());
    }

    public function testASubscriptionWithNoSecretTakesAnUnsignedDelivery(): void
    {
        $this->assertSame(200, $this->deliver('<feed/>')->getStatusCode());
        $this->assertCount(1, $this->triggered);
    }

    /** @return array<string, array{0: string}> */
    public static function methods(): array
    {
        return ['sha256' => ['sha256'], 'sha384' => ['sha384'], 'sha512' => ['sha512']];
    }

    /**
     * A delivery signed with any of the three hash methods is accepted and triggers the site's event once.
     *
     * @dataProvider methods
     */
    public function testASignedDeliveryIsAcceptedAndTriggersOnce(string $method): void
    {
        $this->secret = str_repeat('ab', 32);

        $response = $this->deliver(" <feed/>\n", ['X-Hub-Signature' => $this->signed(" <feed/>\n", $method)]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertCount(1, $this->triggered);
        $this->assertSame('<feed/>', $this->triggered[0][1]['data']);
    }

    /** @return array<string, array{0: string|null}> */
    public static function badSignatures(): array
    {
        $good = hash_hmac('sha256', '<feed/>', str_repeat('ab', 32));

        return [
            'missing' => [null],
            'empty' => [''],
            'no method' => [$good],
            'the wrong secret' => ['sha256=' . hash_hmac('sha256', '<feed/>', 'another secret')],
            'another body' => ['sha256=' . hash_hmac('sha256', 'another body', str_repeat('ab', 32))],
            'sha1' => ['sha1=' . hash_hmac('sha1', '<feed/>', str_repeat('ab', 32))],
            'an unknown method' => ['md5=' . hash_hmac('md5', '<feed/>', str_repeat('ab', 32))],
            'a method that is not text' => ['=' . $good],
            'a signature that is too short' => ['sha256=' . substr($good, 0, 40)],
            'a signature that is too long' => ['sha256=' . $good . '00'],
            'the method of another length' => ['sha512=' . $good],
            'upper case hex of another body' => ['sha256=' . strtoupper(hash_hmac('sha256', 'x', str_repeat('ab', 32)))],
        ];
    }

    /**
     * A delivery with a missing or wrong signature is answered as an accepted one, so a sender learns nothing, and triggers nothing.
     *
     * @dataProvider badSignatures
     */
    public function testABadSignatureAnswersAsAnAcceptedDeliveryDoesAndTriggersNothing(?string $signature): void
    {
        $this->secret = str_repeat('ab', 32);

        $response = $this->deliver('<feed/>', $signature === null ? [] : ['X-Hub-Signature' => $signature]);

        $this->assertSame(200, $response->getStatusCode(), 'the spec: do not tell whoever sent it');
        $this->assertSame('', $response->getContent());
        $this->assertSame([], $this->triggered);
    }

    // Catches: a subscription made with a secret taking unsigned content because the secret could not be found (the site cannot tell a lost secret from one that
    // was never made, so a subscription that should have one is refused until it is made again).
    public function testADeliveryToASubscriptionThatShouldHaveASecretButHasNoneIsIgnoredEvenWhenSigned(): void
    {
        $this->secret = '';
        $this->secretExpected = true;

        $unsigned = $this->deliver('<feed/>');
        $signedWithAGuess = $this->deliver('<feed/>', ['X-Hub-Signature' => $this->signed('<feed/>', 'sha256', 'a guess')]);

        $this->assertSame(200, $unsigned->getStatusCode(), 'the sender is not told');
        $this->assertSame(200, $signedWithAGuess->getStatusCode());
        $this->assertSame([], $this->triggered);
        $this->assertContains('WebSub: a delivery for a subscription whose secret is not found was ignored', $this->logged);
    }

    // Catches: a subscription to a hub that is not https (no secret was ever sent) being refused: the site would take no content from it at all.
    public function testASubscriptionThatWasNeverGivenASecretTakesAnUnsignedDelivery(): void
    {
        $this->secret = '';
        $this->secretExpected = false;

        $this->assertSame(200, $this->deliver('<feed/>')->getStatusCode());
        $this->assertCount(1, $this->triggered);
    }

    public function testTheSecretIsNeverLogged(): void
    {
        $this->secret = 'S3CRET-' . str_repeat('ab', 28);

        $this->deliver('<feed/>', ['X-Hub-Signature' => 'sha256=' . str_repeat('0', 64)]);
        $this->deliver('<feed/>', ['X-Hub-Signature' => $this->signed('<feed/>')]);

        $this->assertNotSame([], $this->logged);
        $this->assertStringNotContainsString($this->secret, implode("\n", $this->logged));
        $this->assertStringNotContainsString(str_repeat('0', 64), implode("\n", $this->logged));
    }
}

/** A double of the drawing: the page is a marker, a template its name. */
final class WebSubDrawerDouble implements PageDrawer
{
    /** The page's template type. */
    public function templateType(): string
    {
        return 'default';
    }

    /** Says the request is not an API request. */
    public function isApiRequest(): bool
    {
        return false;
    }

    /** Does nothing. */
    public function finishSession(): void
    {
    }

    /** No trace. */
    public function forwardTrace(?array $frames): ?string
    {
        return null;
    }

    /** A fixed address. */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /** The address unchanged. */
    public function urlWithVar(string $name, string $value, string $url): string
    {
        return $url;
    }

    /** The template's name in angle brackets. */
    public function drawTemplate(string $name, array $vars): string
    {
        return '<' . $name . '>';
    }

    /** A fixed drawn page. */
    public function drawPage(array $vars, int $status, string $shell = 'shell'): DrawnPage
    {
        return new DrawnPage('page', [['Content-type', 'text/html']]);
    }
}
