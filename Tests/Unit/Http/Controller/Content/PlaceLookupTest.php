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

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-11-29 12:00:00');
        $this->pool = new ArrayAdapter(0, false, 0, 0, $this->clock);
        $this->requests = [];
    }

    /**
     * @param list<MockResponse>|null $answers what the server answers, in order (the last repeats)
     */
    private function lookup(?string $setting, ?array $answers = null, $pool = null): PlaceLookup
    {
        $answers ??= [new MockResponse(self::CAFE)];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = [$url, $options];

            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        });
        $geocoding = new class ($setting) implements Geocoding {
            public function __construct(private readonly ?string $setting)
            {
            }

            public function endpoint(): ?string
            {
                return $this->setting;
            }
        };
        $pool ??= $this->pool;

        return new PlaceLookup($geocoding, static fn () => $client, static fn () => $pool, static fn () => new NullLogger());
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
}
