<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * The WebSub callback (`/pubsub/callback/<subscriber>/<subscription>`) over HTTP: which verification it answers with the hub's challenge, what each
 * request leaves in the subscriber's list of pending subscriptions, and which events a delivery triggers. Signed deliveries, the topic and the lease are
 * held by `WebSubDeliveryTest`; the callback's rules one by one, by `Tests\Unit\Http\Controller\WebSub\WebSubCallbacksTest`.
 *
 * The subscriber is Bob and the subscription is Ada, whose ids are fixed. Each case writes the pending list the way the listener of `follow` writes it (an
 * object of two lists: both hold the followed user's record id) and makes its request as the hub does (no session unless a case says so). Ada's hub is not
 * https, so the site sent it no secret and a delivery with no signature is the one the subscription takes.
 */
final class WebSubCallbackTest extends PermalinkSiteCase
{
    private const CHALLENGE = 'challenge-1234';

    private const FEED = '<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>Ada</title></feed>';

    private const NOBODY = '00000000000040008000000000000fff';

    private static string $eventsFile = '';

    /**
     * Makes the file the site records the WebSub callback's events in.
     */
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$eventsFile = (string) tempnam(sys_get_temp_dir(), 'idno-websub-');
    }

    /**
     * Removes the file of recorded events.
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$eventsFile !== '' && is_file(self::$eventsFile)) {
            unlink(self::$eventsFile);
        }
        self::$eventsFile = '';
        parent::tearDownAfterClass();
    }

    /**
     * This page's tests need no content owned by a member, so the shared site is seeded without it.
     */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /**
     * Tells the site to record the callback's events in the events file, and to be a private community for the tests that ask for one.
     */
    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_RECORD_WEBSUB' => self::$eventsFile] + (str_contains($this->getName(), 'PrivateSite') ? ['IDNO_WALLED_GARDEN' => '1'] : []);
    }

    /**
     * Writes Bob's pending list as the follow listener writes it. `$subscribe` and `$unsubscribe` hold `uuid`, `id` and `bob` (the followed user's
     * uuid, their id and Bob's own uuid); null leaves the list out. `$raw`, when given, is stored in place of the list.
     *
     * @param list<string>|null $subscribe What to list under `subscribe`, as names of the values above; null leaves the list out
     * @param list<string>|null $unsubscribe What to list under `unsubscribe`, named the same way; null leaves the list out
     */
    private function pend(?array $subscribe, ?array $unsubscribe, ?string $raw = null): void
    {
        $this->seedPermalinkContent();
        $code = <<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        $bob = \Idno\Entities\User::getByHandle('bob');
        $values = ['uuid' => $ada->getUUID(), 'id' => $ada->getID(), 'bob' => $bob->getUUID()];
        // What makes the subscription a real one: Ada's feed and hub, and Bob following her
        $ada->pubsub_self = 'https://ada.example/feed';
        $ada->pubsub_hub = 'http://hub.example/';
        if (!$ada->save(true)) {
            throw new \RuntimeException('ada not saved');
        }
        $bob->following = [$ada->getID() => ['name' => 'Ada Admin']];
        $raw = json_decode(%RAW%, true);
        if ($raw !== null) {
            $bob->pubsub_pending = $raw;
        } else {
            $pending = new \stdClass();
            $subscribe = json_decode(%SUBSCRIBE%, true);
            $unsubscribe = json_decode(%UNSUBSCRIBE%, true);
            if ($subscribe !== null) {
                $pending->subscribe = array_map(static fn (string $name): string => $values[$name], $subscribe);
            }
            if ($unsubscribe !== null) {
                $pending->unsubscribe = array_map(static fn (string $name): string => $values[$name], $unsubscribe);
            }
            $bob->pubsub_pending = serialize($pending);
        }
        if (!$bob->save(true)) {
            throw new \RuntimeException('bob not saved');
        }

        return true;
        PHP;
        $this->runInSite(str_replace(['%RAW%', '%SUBSCRIBE%', '%UNSUBSCRIBE%'], [$this->literal(json_encode($raw)), $this->literal(json_encode($subscribe)), $this->literal(json_encode($unsubscribe))], $code));
        $this->events();
    }

    /** Bob's pending list as stored, as JSON, the site's ids written as names (`{ada-id}`, `{bob-uuid}`); what is not a list is its raw text. */
    private function storedPending(): string
    {
        $code = <<<'PHP'
        $ada = \Idno\Entities\User::getByHandle('ada');
        $bob = \Idno\Entities\User::getByHandle('bob');
        $stored = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class)->findById('entities', $bob->getID())['pubsub_pending'] ?? null;
        $pending = is_string($stored) ? unserialize($stored, ['allowed_classes' => [\stdClass::class]]) : null;
        $text = $pending instanceof \stdClass ? (string) json_encode($pending, JSON_UNESCAPED_SLASHES) : 'raw ' . var_export($stored, true);

        return str_replace([$ada->getUUID(), $ada->getID(), $bob->getUUID()], ['{ada-id}', '{ada-id}', '{bob-uuid}'], $text);
        PHP;

        return (string) $this->runInSite($code);
    }

    /** @return list<array<string, mixed>> the events recorded since this was last asked */
    private function events(): array
    {
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents(self::$eventsFile))));
        file_put_contents(self::$eventsFile, '');

        return array_map(static fn (string $line): array => json_decode($line, true), $lines);
    }

    /**
     * Builds the callback's address for a subscriber and a subscription (default Bob and Ada).
     *
     * @return string The address, with the query appended when there is one
     */
    private function address(string $query = '', ?string $subscriber = null, ?string $subscription = null): string
    {
        $ids = $this->seedPermalinkContent()['ids'];

        return 'pubsub/callback/' . ($subscriber ?? $ids['bob']) . '/' . ($subscription ?? $ids['ada']) . ($query === '' ? '' : '?' . $query);
    }

    /**
     * Builds the query a hub sends to verify a subscription, with the mode, topic, challenge and lease length, spelled with the given prefix.
     */
    private function challenge(string $mode, string $challenge = self::CHALLENGE, string $topic = 'https://ada.example/feed', string $spelling = 'hub.'): string
    {
        return http_build_query([$spelling . 'mode' => $mode, $spelling . 'topic' => $topic, $spelling . 'challenge' => $challenge, $spelling . 'lease_seconds' => '3600']);
    }

    /** The hub's challenge is echoed, as plain text, only for a subscription the site asked for and still waits on; the verified one leaves the list. */
    public function testAPendingSubscriptionIsVerifiedWithItsChallengeAndLeavesTheList(): void
    {
        $verified = [
            ['a subscription', ['id'], null, $this->address($this->challenge('subscribe')), 'visitor', self::CHALLENGE, '{"subscribe":[]}'],
            ['among others', ['bob', 'id'], ['id'], $this->address($this->challenge('subscribe')), 'visitor', self::CHALLENGE, '{"subscribe":["{bob-uuid}"],"unsubscribe":["{ada-id}"]}'],
            ['the fields spelled hub_', ['id'], null, $this->address($this->challenge('subscribe', 'underscore-5678', 'https://ada.example/feed', 'hub_')), 'visitor', 'underscore-5678', '{"subscribe":[]}'],
            ['a trailing slash', ['id'], null, str_replace('?', '/?', $this->address($this->challenge('subscribe'))), 'visitor', self::CHALLENGE, '{"subscribe":[]}'],
            ['a member\'s session', ['id'], null, $this->address($this->challenge('subscribe')), 'member', self::CHALLENGE, '{"subscribe":[]}'],
            ['an unsubscription', null, ['id'], $this->address($this->challenge('unsubscribe')), 'visitor', self::CHALLENGE, '{"unsubscribe":[]}'],
        ];
        foreach ($verified as [$why, $subscribe, $unsubscribe, $path, $viewer, $challenge, $stored]) {
            $this->pend($subscribe, $unsubscribe);
            $answer = $this->site()->request('GET', $path, $this->asViewer($viewer));
            $this->assertSame(200, $answer->status, $why);
            $this->assertSame($challenge, $answer->body, $why);
            $this->assertSame('text/plain; charset=utf-8', $answer->header('Content-Type'), $why);
            $this->assertSame($stored, $this->storedPending(), $why . ': the list as stored');
            $this->assertSame([], $this->events(), $why);
        }
    }

    /**
     * Anyone who knows the address must not confirm a subscription the site did not ask for: a request that is no verification of a pending subscription,
     * or that names one that is not there, is refused, is not answered with the challenge, and leaves the list as it was. A HEAD consumes nothing.
     */
    public function testWhatIsNoVerificationOfAPendingSubscriptionIsRefusedAndChangesNothing(): void
    {
        $subscribe = $this->challenge('subscribe');
        $refused = [
            ['nothing pending', [], null, null, $this->address($subscribe), 403],
            ['another subscription pending', ['bob'], null, null, $this->address($subscribe), 403],
            ['only the unsubscription pending', [], ['id'], null, $this->address($subscribe), 403],
            ['an unsubscription with nothing pending', ['id'], [], null, $this->address($this->challenge('unsubscribe')), 403],
            ['an unsubscription with only the subscription pending', ['id'], null, null, $this->address($this->challenge('unsubscribe')), 403],
            ['another topic', ['id'], null, null, $this->address($this->challenge('subscribe', self::CHALLENGE, 'https://elsewhere.example/feed')), 403],
            ['no challenge', ['id'], null, null, $this->address('hub.mode=subscribe'), 403],
            ['no mode', ['id'], ['id'], null, $this->address('hub.challenge=abc'), 403],
            ['another mode', ['id'], ['id'], null, $this->address($this->challenge('denied')), 403],
            ['no parameters', ['id'], null, null, $this->address(), 403],
            ['a mode that is a list', ['id'], null, null, $this->address('hub.mode[]=subscribe&hub.challenge=abc'), 403],
            ['no lists', null, null, null, $this->address($subscribe), 403],
            ['a pending list that is nothing', null, null, '', $this->address($subscribe), 403],
            ['a pending list that is text', null, null, serialize('text'), $this->address($subscribe), 403],
            ['an unknown subscriber', ['id'], null, null, $this->address($subscribe, self::NOBODY), 410],
            ['an unknown subscription', ['id'], null, null, $this->address($subscribe, null, self::NOBODY), 410],
            ['both unknown', ['id'], null, null, $this->address($subscribe, '00000000000040008000000000000ffe', self::NOBODY), 410],
        ];
        foreach ($refused as [$why, $sub, $unsub, $raw, $path, $status]) {
            $this->pend($sub, $unsub, $raw);
            $before = $this->storedPending();
            $answer = $this->site()->request('GET', $path);
            $this->assertSame($status, $answer->status, $why);
            // (a hub confirms by the body being the challenge: the refusal page names its own address, query and all, which is no confirmation)
            $this->assertNotSame(self::CHALLENGE, trim($answer->body), $why);
            $this->assertSame($before, $this->storedPending(), $why . ': the list is as it was');
            $this->assertSame([], $this->events(), $why);
        }

        $this->pend(['id'], null);
        $head = $this->site()->request('HEAD', $this->address($subscribe));
        $this->assertSame(200, $head->status, 'a HEAD of a pending subscription');
        $this->assertSame('', $head->body);
        $this->assertSame('{"subscribe":["{ada-id}"]}', $this->storedPending(), 'a HEAD consumes nothing');
        $this->pend([], null);
        $this->assertSame(403, $this->site()->request('HEAD', $this->address($subscribe))->status, 'a HEAD with nothing pending');
    }

    /** A delivery is handed to the listeners of `websub/received` as nobody, whoever's session it carries, and changes no subscription; one to no subscription is gone. */
    public function testADeliveryIsHandedOnAsNobodyAndOneToNoSubscriptionIsGone(): void
    {
        $feed = ['Content-Type' => 'application/atom+xml'];
        $delivered = [
            ['a feed', 'visitor', self::FEED, ''],
            ['a feed with white space around it', 'visitor', "  \n" . self::FEED . "\n\n", ''],
            ['no body', 'visitor', null, ''],
            ['a member\'s session', 'member', self::FEED, ''],
            ['an administrator\'s session', 'admin', self::FEED, ''],
            ['a query that looks like a verification', 'visitor', self::FEED, $this->challenge('subscribe')],
        ];
        foreach ($delivered as [$why, $viewer, $body, $query]) {
            $this->pend(['id'], null);
            $answer = $this->site()->request('POST', $this->address($query), $this->asViewer($viewer, $feed), $body);
            $this->assertSame(200, $answer->status, $why);
            $this->assertSame('', $answer->body, $why);
            $events = $this->events();
            $this->assertCount(1, $events, $why);
            $this->assertSame('websub/received', $events[0]['event'], $why);
            $this->assertSame(['bob', 'ada'], [$events[0]['subscriber'], $events[0]['subscription']], $why);
            $this->assertNull($events[0]['user'], $why . ': as nobody');
            $this->assertSame(trim((string) $body), trim((string) $events[0]['data']), $why);
            $this->assertSame('{"subscribe":["{ada-id}"]}', $this->storedPending(), $why . ': no subscription is changed');
        }

        foreach (['an unknown subscriber' => [self::NOBODY, null], 'an unknown subscription' => [null, self::NOBODY]] as $why => [$subscriber, $subscription]) {
            $this->pend(['id'], null);
            $answer = $this->site()->request('POST', $this->address('', $subscriber, $subscription), $feed, self::FEED);
            $this->assertSame(410, $answer->status, $why);
            $this->assertSame([], $this->events(), $why);
        }
    }

    /** The callback takes GET, HEAD and POST: an OPTIONS is answered with no body, another method is not served, and a malformed Host is refused first. */
    public function testTheCallbackTakesOnlyTheHubsMethods(): void
    {
        $this->pend(['id'], null);
        $path = $this->address($this->challenge('subscribe'));
        $this->assertSame(204, $this->site()->request('OPTIONS', $this->address())->status);
        foreach (['PUT', 'DELETE'] as $method) {
            $this->assertSame(404, $this->site()->request($method, $path)->status, $method);
        }
        $malformed = $this->site()->request('GET', $path, ['Host' => 'bad host!']);
        $this->assertSame(400, $malformed->status);
        $this->assertNotSame(self::CHALLENGE, trim($malformed->body));
        $this->assertSame('{"subscribe":["{ada-id}"]}', $this->storedPending(), 'none of them consumed the subscription');
    }

    /** A private site still follows feeds: its callback is open to a hub, verifies what is pending, and takes a delivery. */
    public function testTheCallbackIsOpenToAHubOnAPrivateSite(): void
    {
        $subscribe = $this->address($this->challenge('subscribe'));
        foreach (['visitor', 'member'] as $viewer) {
            $this->pend(['id'], null);
            $answer = $this->site()->request('GET', $subscribe, $this->asViewer($viewer));
            $this->assertSame(200, $answer->status, $viewer);
            $this->assertSame(self::CHALLENGE, $answer->body, $viewer);
            $this->assertSame('{"subscribe":[]}', $this->storedPending(), $viewer);
        }
        $this->pend([], null);
        $this->assertSame(403, $this->site()->request('GET', $subscribe)->status, 'nothing pending');

        $this->pend(['id'], null);
        $delivery = $this->site()->request('POST', $this->address(), ['Content-Type' => 'application/atom+xml'], self::FEED);
        $this->assertSame(200, $delivery->status);
        $this->assertSame(['websub/received'], array_column($this->events(), 'event'));
        $this->assertSame(410, $this->site()->request('POST', $this->address('', self::NOBODY), ['Content-Type' => 'application/atom+xml'], self::FEED)->status);
        $this->assertSame([], $this->events());
    }
}
