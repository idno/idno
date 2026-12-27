<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Controller\Content;

use Idno\Http\Controller\Content\Geocoding;
use Idno\Http\Controller\Content\PlaceLookup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The place lookup of the check-in form is what keeps the site within the usage policy of OpenStreetMap's public Nominatim server: it can be switched
 * off or pointed elsewhere, asks for a position at most once (the answer is kept), at most once a second whoever asks, and tells the server nothing but
 * the position.
 */
final class PlaceLookupTest extends TestCase
{
    private const CAFE = '{"display_name":"The Cafe, 2 Cafe Road, Springfield","address":{"shop":"The Cafe","road":"Cafe Road"}}';

    /** @var list<array{string, array<string, mixed>}> */
    private array $requests = [];

    private MockClock $clock;

    private ArrayAdapter $pool;

    /**
     * Sets the clock to a fixed time, an empty pool and no recorded requests.
     */
    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-29 12:00:00');
        $this->pool = new ArrayAdapter(0, false, 0, 0, $this->clock);
        $this->requests = [];
    }

    /**
     * Makes the place lookup over a mock server, the pool and the clock of the test.
     *
     * @param string|null $setting The address of the position lookup server; null for none.
     * @param list<MockResponse>|null $answers what the server answers, in order (the last repeats)
     * @param mixed $pool The cache pool the lookup keeps its answers in; the test's own pool when null.
     * @param string|null $searchSetting The address of the search server; null for none.
     * @param string $member The member the lookup is made for.
     */
    private function lookup(?string $setting, ?array $answers = null, $pool = null, ?string $searchSetting = null, string $member = 'ada'): PlaceLookup
    {
        $answers ??= [new MockResponse(self::CAFE)];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = [$url, $options];

            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        });
        $geocoding = new class ($setting, $searchSetting, $member) implements Geocoding {
            /**
             * Keeps the settings the lookup reads.
             */
            public function __construct(private readonly ?string $setting, private readonly ?string $search, private readonly string $member)
            {
            }

            /**
             * The address of the server that looks up a position; null for none.
             */
            public function endpoint(): ?string
            {
                return $this->setting;
            }

            /**
             * The address of the server that searches for a place by name; null for none.
             */
            public function searchEndpoint(): ?string
            {
                return $this->search;
            }

            /**
             * The name of the member the lookup is made for.
             */
            public function member(): string
            {
                return $this->member;
            }
        };
        $clock = $this->clock;
        $pool ??= $this->pool;

        return new PlaceLookup($geocoding, static fn () => $client, static fn () => $pool, static fn () => new NullLogger(), static fn (): int => $clock->now()->getTimestamp());
    }

    // Catches: a lookup repeated for the same place asking the public server again (the policy asks for a cache)
    public function testTheSecondLookupOfAPlaceIsAnsweredFromTheCacheAndAsksNoOne(): void
    {
        $lookup = $this->lookup(null);

        $first = $lookup->at(51.5033, -0.1195);
        $second = $lookup->at(51.5033, -0.1195);

        $this->assertSame(['status' => 'ok', 'name' => 'The Cafe', 'display_name' => 'The Cafe, 2 Cafe Road, Springfield'], $first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->requests);
    }

    // Catches: two positions a few metres apart each costing a request (the key is the position to four decimal places)
    public function testPositionsWithinElevenMetresShareOneRequestAndAskForTheRoundedPosition(): void
    {
        $lookup = $this->lookup(null);

        $lookup->at(51.50331, -0.11949);
        $lookup->at(51.50334, -0.11951);

        $this->assertCount(1, $this->requests);
        parse_str((string) parse_url($this->requests[0][0], PHP_URL_QUERY), $query);
        $this->assertSame('51.5033', $query['lat']);
        $this->assertSame('-0.1195', $query['lon']);
    }

    // Catches: a site whose owner switched the lookup off (an empty setting) still asking someone
    public function testAnEmptySettingMakesNoRequestAtAll(): void
    {
        $lookup = $this->lookup('');

        $this->assertSame(['status' => 'off'], $lookup->at(51.5033, -0.1195));
        $this->assertSame([], $this->requests);
    }

    // Catches: a setting that is no web address (a script address, user information, a file) being fetched
    public function testASettingThatIsNoPlainWebAddressIsOffAndAsksNoOne(): void
    {
        foreach (['ftp://example.com/reverse', 'javascript:alert(1)', 'https://user:pass@example.com/reverse', 'file:///etc/passwd', 'https://', 'https://exa mple.com/', 'not a url'] as $setting) {
            $this->assertSame(['status' => 'off'], $this->lookup($setting)->at(1.0, 2.0), $setting);
        }
        $this->assertSame([], $this->requests);
    }

    // Catches: an owner's own Nominatim not being used, or its address being mangled
    public function testAnOwnersOwnAddressIsAskedWithTheQueryAddedToIt(): void
    {
        $this->lookup('https://nominatim.example.org/reverse')->at(1.0, 2.0);
        $this->clock->sleep(2);
        $this->lookup('https://other.example.org/lookup?key=abc')->at(3.0, 4.0);

        $this->assertStringStartsWith('https://nominatim.example.org/reverse?', $this->requests[0][0]);
        $this->assertStringStartsWith('https://other.example.org/lookup?key=abc&', $this->requests[1][0]);
    }

    // Catches: the request telling the public server more than the position (the site's address, a member, a cookie, a referrer)
    public function testTheRequestCarriesNothingButThePosition(): void
    {
        $this->lookup(null)->at(51.5033, -0.1195);

        [$url, $options] = $this->requests[0];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(['format', 'lat', 'lon', 'zoom'], array_keys($query));
        $this->assertStringStartsWith('https://nominatim.openstreetmap.org/reverse?', $url);
        $headers = array_map('strtolower', array_map(static fn ($header): string => explode(':', (string) $header)[0], (array) ($options['headers'] ?? [])));
        foreach (['cookie', 'authorization', 'referer', 'origin', 'x-forwarded-for'] as $name) {
            $this->assertNotContains($name, $headers);
        }
        $this->assertSame(0, $options['max_redirects']);
    }

    // Catches: more than one request a second leaving the site (the policy's limit), and a second one being queued instead of answered
    public function testASecondPositionWithinASecondIsBusyAndAsksNoOneUntilTheSecondIsOver(): void
    {
        $lookup = $this->lookup(null);

        $lookup->at(51.5033, -0.1195);
        $busy = $lookup->at(40.0, -3.0);
        $this->clock->sleep(2);
        $later = $lookup->at(40.0, -3.0);

        $this->assertSame(['status' => 'busy'], $busy);
        $this->assertSame('ok', $later['status']);
        $this->assertCount(2, $this->requests);
    }

    // Catches: a server that is down being asked again for the same place at every click (a failed lookup is kept ten minutes)
    public function testAFailedLookupIsKeptTenMinutes(): void
    {
        $lookup = $this->lookup(null, [new MockResponse('', ['http_code' => 500]), new MockResponse(self::CAFE)]);

        $this->assertSame(['status' => 'unavailable'], $lookup->at(51.5033, -0.1195));
        $this->clock->sleep(5);
        $this->assertSame(['status' => 'unavailable'], $lookup->at(51.5033, -0.1195));
        $this->assertCount(1, $this->requests);
        $this->clock->sleep(PlaceLookup::FAILED_SECONDS);
        $this->assertSame('ok', $lookup->at(51.5033, -0.1195)['status']);
        $this->assertCount(2, $this->requests);
    }

    // Catches: a site with its cache switched off making a lookup per click, with no way to keep the one-a-second limit
    public function testASiteThatCannotKeepTheRateMakesNoLookup(): void
    {
        $lookup = $this->lookup(null, null, new NullAdapter());

        $this->assertSame(['status' => 'off'], $lookup->at(51.5033, -0.1195));
        $this->assertSame([], $this->requests);
    }

    // Catches: what another server sends being passed on as markup or as a very long string, or an error object being shown as a place
    public function testWhatTheServerSendsIsKeptAsShortTextOnly(): void
    {
        $hostile = (string) json_encode(['display_name' => "A\u{0007}B\u{202E}" . str_repeat('x', 1000), 'address' => ['shop' => ['not text'], 'road' => 'R']]);
        $found = $this->lookup(null, [new MockResponse($hostile)])->at(1.0, 2.0);
        $this->clock->sleep(2);
        $none = $this->lookup(null, [new MockResponse('{"error":"Unable to geocode"}')])->at(3.0, 4.0);

        $this->assertSame('ok', $found['status']);
        $this->assertSame(PlaceLookup::MAX_TEXT, mb_strlen($found['display_name']));
        $this->assertStringStartsWith('AB', $found['display_name']);
        $this->assertSame('', $found['name']);
        $this->assertSame(['status' => 'unavailable'], $none);
    }

    private const SEARCH = '[{"lat":"51.503300","lon":"-0.119500","name":"The Cafe","display_name":"The Cafe, 2 Cafe Road, Springfield"},{"lat":"1","lon":"2","display_name":"Another"}]';

    // Catches: a typed place not being found, or the same words asked again (in other letters or spaces) asking the server again
    public function testATypedPlaceIsFoundAndTheSameWordsAreAnsweredFromTheCache(): void
    {
        $lookup = $this->lookup(null, [new MockResponse(self::SEARCH)]);

        $first = $lookup->search('The Cafe, Springfield');
        $second = $lookup->search("  the  CAFE,\tSpringfield ");

        $this->assertSame(['status' => 'ok', 'latitude' => 51.5033, 'longitude' => -0.1195, 'name' => 'The Cafe', 'display_name' => 'The Cafe, 2 Cafe Road, Springfield'], $first);
        $this->assertSame($first, $second);
        $this->assertCount(1, $this->requests);
        parse_str((string) parse_url($this->requests[0][0], PHP_URL_QUERY), $query);
        $this->assertSame(['format', 'q', 'limit'], array_keys($query));
        $this->assertSame('1', $query['limit']);
        $this->assertStringStartsWith('https://nominatim.openstreetmap.org/search?', $this->requests[0][0]);
    }

    // Catches: a long text being sent whole to the public server (the question is cut to 200 characters)
    public function testAVeryLongQuestionIsCutBeforeItIsAsked(): void
    {
        $this->lookup(null, [new MockResponse(self::SEARCH)])->search(str_repeat('a', 500));

        parse_str((string) parse_url($this->requests[0][0], PHP_URL_QUERY), $query);
        $this->assertSame(PlaceLookup::MAX_QUERY, strlen($query['q']));
    }

    // Catches: a search on a site whose owner switched the lookup off, or whose setting names an address the search cannot be made from
    public function testASearchIsOffWhenTheLookupIsOffOrNoSearchAddressCanBeMade(): void
    {
        $this->assertSame(['status' => 'off'], $this->lookup('')->search('x'));
        $this->assertSame(['status' => 'off'], $this->lookup('https://nominatim.example.org/lookup')->search('x'));
        $this->assertSame(['status' => 'off'], $this->lookup('', null, null, 'https://nominatim.example.org/search')->search('x'));
        $this->assertSame([], $this->requests);
    }

    // Catches: an owner's own search address not being used, or the one made from the reverse address being wrong
    public function testTheSearchAddressIsMadeFromTheReverseAddressOrSetOnItsOwn(): void
    {
        $this->lookup('https://nominatim.example.org/nominatim/reverse')->search('a');
        $this->clock->sleep(2);
        $this->lookup('https://nominatim.example.org/lookup', null, null, 'https://search.example.org/find?key=k')->search('b');

        $this->assertStringStartsWith('https://nominatim.example.org/nominatim/search?', $this->requests[0][0]);
        $this->assertStringStartsWith('https://search.example.org/find?key=k&', $this->requests[1][0]);
    }

    // Catches: a result with a position that is no position (text, out of range) being passed to the form
    public function testAResultWithNoUsablePositionIsUnavailable(): void
    {
        foreach (['[]', '[{"lat":"x","lon":"1"}]', '[{"lat":"91","lon":"1"}]', '[{"lat":"1","lon":"181"}]', '{"error":"x"}', '[{"lat":["1"],"lon":"1"}]'] as $body) {
            $this->clock->sleep(2);
            $this->assertSame(['status' => 'unavailable'], $this->lookup(null, [new MockResponse($body)])->search('q' . $body), $body);
        }
    }

    // Catches: one member using the whole site's rate or filling the cache: more than ten lookups in a minute are refused for that member only
    public function testOneMemberMayCauseTenLookupsAMinuteAndAnotherMemberIsNotAffected(): void
    {
        $ada = $this->lookup(null, [new MockResponse(self::SEARCH)], null, null, 'ada');
        for ($i = 1; $i <= PlaceLookup::PER_MEMBER_PER_MINUTE; $i++) {
            $this->clock->sleep(2);
            $this->assertSame('ok', $ada->search('place ' . $i)['status'], (string) $i);
        }
        $this->clock->sleep(2);

        $this->assertSame(['status' => 'busy'], $ada->search('one too many'));
        $this->assertSame('ok', $this->lookup(null, [new MockResponse(self::SEARCH)], null, null, 'bob')->search('bob asks')['status']);
        $this->clock->sleep(60);
        $this->assertSame('ok', $ada->search('a minute later')['status']);
    }

    // Catches: a "busy" answer from the site's one-a-second gate using up one of the member's ten lookups a minute
    public function testABusyAnswerFromTheSitesGateCostsTheMemberNothing(): void
    {
        $ada = $this->lookup(null, [new MockResponse(self::SEARCH)]);
        $this->clock->sleep(2);
        $this->assertSame('ok', $ada->search('first')['status']);
        for ($i = 0; $i < 30; $i++) {
            $this->assertSame(['status' => 'busy'], $ada->search('too soon ' . $i), 'the gate is kept for a second');
        }
        $this->clock->sleep(2);

        $this->assertSame('ok', $ada->search('a second later')['status'], 'thirty busy answers left the member their lookups');
    }

    // Catches: a lookup answered from the cache being counted against the member (it asks no one)
    public function testAnAnswerFromTheCacheCostsTheMemberNothing(): void
    {
        $ada = $this->lookup(null, [new MockResponse(self::SEARCH)]);
        for ($i = 0; $i < 30; $i++) {
            $this->assertSame('ok', $ada->search('the same words')['status']);
        }
        $this->assertCount(1, $this->requests);
    }

    // Catches: two lookups in the same moment both passing the once-a-second gate when the pool shows the other one's write
    public function testTheOneASecondGateIsGivenToTheCallerWhoseWriteStands(): void
    {
        $pool = new class ($this->clock) extends ArrayAdapter {
            private bool $raced = false;

            /**
             * Keeps the clock the pool tells time by.
             *
             * @param \Symfony\Component\Clock\ClockInterface $clock The clock the pool tells expiry by.
             */
            public function __construct($clock)
            {
                parent::__construct(0, false, 0, 0, $clock);
            }

            /**
             * Saves the item, and the first time the gate's item is saved lets a second process write its own token straight after.
             */
            public function save(\Psr\Cache\CacheItemInterface $item): bool
            {
                $saved = parent::save($item);
                if (!$this->raced && $item->getKey() === 'idno_geocoder_gate') {
                    $this->raced = true;
                    // another process writes its own token straight after
                    $other = parent::getItem('idno_geocoder_gate')->set('someone else')->expiresAfter(1);
                    parent::save($other);
                }

                return $saved;
            }
        };

        $this->assertSame(['status' => 'busy'], $this->lookup(null, null, $pool)->at(1.0, 2.0));
        $this->assertSame([], $this->requests);
    }
}
