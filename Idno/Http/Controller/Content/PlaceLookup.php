<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Content;

use Idno\Http\Client\BoundedBody;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The name and address of the place at a position, for the check-in form: what a member's browser asks of the site when the member asks for it
 * (the button, a marker moved), never on a timer and never as they type. It is made to meet the usage policy of OpenStreetMap's public Nominatim
 * server (https://operations.osmfoundation.org/policies/nominatim/):
 *
 * - the lookup is the `geocoder_url` setting (the public server's reverse address unless the site's owner changed it): an owner can point it at their own
 *   Nominatim, or set it empty to switch the lookup off, and then no request is ever made;
 * - the position is rounded to four decimal places (about eleven metres) before anything is asked or kept, and the request carries nothing but it: the site's
 *   own client (which says what application it is in its `User-Agent`), no address of the site, no cookie, no member;
 * - the answer is kept in the site's cache pool for thirty days under the rounded position, so asking again for the same place asks no one; a failed
 *   lookup is kept for ten minutes;
 * - at most one request a second leaves the site, whoever asks: a request that would be the second is answered "busy", never queued. A site whose cache is
 *   switched off cannot keep that count, so it makes no lookup.
 *
 * The address is one the site's administrator chose, so the SITE client fetches it (with a short limit on time and size and no redirect). What comes back is
 * never trusted: only text is kept, with control characters taken out and a length limit.
 */
final class PlaceLookup
{
    /** The public Nominatim server's reverse address, used while the setting is not set. */
    public const DEFAULT_ENDPOINT = 'https://nominatim.openstreetmap.org/reverse';

    /** The most characters of a typed place a search lookup sends (the rest is cut). */
    public const MAX_QUERY = 200;

    /** How many lookups that reach another server one member may cause in a minute (a lookup answered from the cache costs none). */
    public const PER_MEMBER_PER_MINUTE = 10;

    public const FOUND_SECONDS = 30 * 86400;

    public const FAILED_SECONDS = 600;

    public const MIN_SECONDS_BETWEEN_REQUESTS = 1;

    public const TIMEOUT_SECONDS = 4.0;

    public const MAX_BYTES = 65536;

    public const MAX_TEXT = 300;

    private const GATE_KEY = 'idno_geocoder_gate';

    private bool $warned = false;

    /** @var \Closure(): int the time in seconds (a test's) */
    private readonly \Closure $now;

    /**
     * @param Geocoding                          $geocoding The place lookup's settings (the addresses to ask) and the member who is asking
     * @param \Closure(): HttpClientInterface    $client    gives the client that asks the server, when a lookup first needs it
     * @param \Closure(): CacheItemPoolInterface $pool      gives the cache that keeps answers and the lookup limits
     * @param \Closure(): LoggerInterface        $logger    gives the logger
     * @param \Closure(): int|null               $now       gives the time in seconds; null uses the clock (a test passes its own)
     */
    public function __construct(
        private readonly Geocoding $geocoding,
        #[AutowireServiceClosure(HttpClientInterface::class)]
        private readonly \Closure $client,
        #[AutowireServiceClosure(CacheItemPoolInterface::class)]
        private readonly \Closure $pool,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
        ?\Closure $now = null,
    )
    {
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * The place at a position. `status` is `ok` (with `name` and `display_name`), `off` (no lookup is configured, or none can be made), `busy` (a lookup
     * was made a moment ago: try again) or `unavailable` (the server gave no place). The position must already be a valid latitude and longitude.
     *
     * @param  float $latitude  The latitude in degrees, between -90 and 90
     * @param  float $longitude The longitude in degrees, between -180 and 180
     * @return array{status: string, name?: string, display_name?: string} The status, and the place's name and full name when it is `ok`
     */
    public function at(float $latitude, float $longitude): array
    {
        $endpoint = $this->endpoint();
        if ($endpoint === null) {
            return ['status' => 'off'];
        }
        $latitude = round($latitude, 4);
        $longitude = round($longitude, 4);
        $key = 'idno_geocode_' . substr(sha1($endpoint), 0, 8) . '_' . $this->coordinate($latitude) . '_' . $this->coordinate($longitude);

        return $this->answer($this->kept($key, fn (): array => $this->ask($endpoint, $latitude, $longitude)));
    }

    /**
     * The position of the place a member typed, for the check-in form's "Find this place" button: the first result of the search address, as `ok` with `latitude`,
     * `longitude`, `name` and `display_name`; or `off`, `busy` or `unavailable` as at() says. The text is trimmed, cut to `MAX_QUERY` characters and
     * kept under its normalised form (case and spaces folded), so the same words asked again ask no one.
     *
     * @param  string $text The place as the member typed it
     * @return array{status: string, latitude?: float, longitude?: float, name?: string, display_name?: string} The status, and the position and names of
     *                                                                                                       the first result when it is `ok`
     */
    public function search(string $text): array
    {
        $endpoint = $this->searchEndpoint();
        $query = mb_substr(trim((string) preg_replace('~[\p{Cc}\s]+~u', ' ', $text)), 0, self::MAX_QUERY);
        if ($endpoint === null) {
            return ['status' => 'off'];
        }
        if ($query === '') {
            return ['status' => 'unavailable'];
        }
        $key = 'idno_geosearch_' . substr(sha1($endpoint), 0, 8) . '_' . sha1(mb_strtolower($query));

        return $this->answer($this->kept($key, fn (): array => $this->find($endpoint, $query)));
    }

    /**
     * What the pool keeps for a key, else (when this member and the site may ask someone) what `$ask` finds, which is then kept.
     *
     * @param  string                   $key The cache key the answer is kept under
     * @param  \Closure(): array<mixed> $ask finds the answer when none is kept
     * @return array<mixed> The kept or found answer, or a `busy` or `off` status when the member or the site may not ask now
     */
    private function kept(string $key, \Closure $ask): array
    {
        try {
            $pool = ($this->pool)();
            $kept = $pool->getItem($key);
            if ($kept->isHit() && is_array($kept->get()) && is_string($kept->get()['status'] ?? null)) {
                return $kept->get();
            }
            // a member over their limit is refused without touching the site's gate; the member is charged only once the site has let the lookup through, so an
            // answer of "busy" from the gate costs them nothing
            if (!$this->memberMayAsk($pool, false)) {
                return ['status' => 'busy'];
            }
            if (!$this->mayAsk($pool)) {
                return ['status' => $this->gateIsKept($pool) ? 'busy' : 'off'];
            }
            $this->memberMayAsk($pool, true);
        } catch (\Throwable $e) {
            $this->warn('the cache could not be used (' . $e::class . ')');

            return ['status' => 'off'];
        }

        $found = $ask();
        try {
            $kept->set($found)->expiresAfter($found['status'] === 'ok' ? self::FOUND_SECONDS : self::FAILED_SECONDS);
            $pool->save($kept);
        } catch (\Throwable) {
            // a pool that cannot be written to only means the next request asks again (after a second)
        }

        return $found;
    }

    /**
     * The address to ask: the setting, or the public server's while it is not set; null when the lookup is off (the setting is empty) or the setting is not
     * a web address.
     *
     * @return string|null The address, or null when the lookup is off
     */
    private function endpoint(): ?string
    {
        $setting = $this->geocoding->endpoint();

        return $this->validAddress($setting === null ? self::DEFAULT_ENDPOINT : trim($setting), 'geocoder_url');
    }

    /**
     * The address of the search: the `geocoder_search_url` setting when it is set, else the reverse address with its last part `reverse` made `search` (the
     * public server's and a Nominatim's own are laid out so), else none. An empty `geocoder_url` switches both off.
     *
     * @return string|null The address, or null when there is none
     */
    private function searchEndpoint(): ?string
    {
        if ($this->endpoint() === null) {
            return null;
        }
        $explicit = $this->geocoding->searchEndpoint();
        if ($explicit !== null) {
            return $this->validAddress(trim($explicit), 'geocoder_search_url');
        }
        $reverse = $this->endpoint();
        $parts = parse_url((string) $reverse);
        if (!is_array($parts) || preg_match('~/reverse/?\z~', (string) ($parts['path'] ?? '')) !== 1) {
            return null;
        }

        return preg_replace('~/reverse(/?)(\?|\z)~', '/search$1$2', (string) $reverse, 1);
    }

    /**
     * The address when it is a plain http or https address with a host (no user, password, fragment or control characters). Null when it is empty,
     * or when it is not usable, in which case a warning names the setting.
     *
     * @param  string $url     The address to check
     * @param  string $setting The name of the setting the address came from, used in the warning
     * @return string|null The address, or null when it is empty or not usable
     */
    private function validAddress(string $url, string $setting): ?string
    {
        if ($url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (
            preg_match('~[\x00-\x20\x7f]~', $url) === 1
            || $parts === false
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            $this->warn('the ' . $setting . ' setting is not a plain web address, so the place lookup is off');

            return null;
        }

        return $url;
    }

    /**
     * Takes the one place a second: false when another lookup was made less than a second ago, or when this site's cache cannot keep the count (the pool
     * answers a miss for what was just saved).
     *
     * @param  CacheItemPoolInterface $pool The cache holding the gate
     * @return bool True when this caller has taken the place and may ask
     */
    private function mayAsk(CacheItemPoolInterface $pool): bool
    {
        $gate = $pool->getItem(self::GATE_KEY);
        if ($gate->isHit()) {
            return false;
        }
        // Each caller writes a token of its own and takes the place only if its own is what is there when it reads again: two callers that read a miss in the
        // same moment do not both pass unless the pool keeps both writes apart (a shared pool answered by a server that writes last wins narrows this, never closes it)
        $token = bin2hex(random_bytes(8));
        $pool->save($gate->set($token)->expiresAfter(self::MIN_SECONDS_BETWEEN_REQUESTS));
        $held = $pool->getItem(self::GATE_KEY);

        return $held->isHit() && $held->get() === $token;
    }

    /**
     * Counts a lookup that would reach another server against the member who asks: at most `PER_MEMBER_PER_MINUTE` in any minute, so one member cannot use
     * the whole site's rate or fill the cache. The count is the member's own item in the pool (the times of their last lookups).
     *
     * @param  CacheItemPoolInterface $pool  The cache holding the member's count
     * @param  bool                   $spend True to count this lookup against the member, false only to check whether they are under the limit
     * @return bool True when the member may make another lookup now
     */
    private function memberMayAsk(CacheItemPoolInterface $pool, bool $spend): bool
    {
        $member = $this->geocoding->member();
        if ($member === '') {
            return false;
        }
        $item = $pool->getItem('idno_geocode_member_' . substr(sha1($member), 0, 16));
        $now = ($this->now)();
        $times = $item->isHit() && is_array($item->get()) ? array_values(array_filter($item->get(), static fn ($t): bool => is_int($t) && $t > $now - 60)) : [];
        if (count($times) >= self::PER_MEMBER_PER_MINUTE) {
            return false;
        }
        if ($spend) {
            $times[] = $now;
            $pool->save($item->set($times)->expiresAfter(60));
        }

        return true;
    }

    /**
     * Whether another lookup was made within the last second, so that the gate is still held.
     */
    private function gateIsKept(CacheItemPoolInterface $pool): bool
    {
        return $pool->getItem(self::GATE_KEY)->isHit();
    }

    /**
     * The place at a position, asked of the server.
     *
     * @param  string $endpoint  The address to ask
     * @param  float  $latitude  The latitude in degrees
     * @param  float  $longitude The longitude in degrees
     * @return array{status: string, name?: string, display_name?: string} `ok` with the place's names, or `unavailable` when the server gave no place
     */
    private function ask(string $endpoint, float $latitude, float $longitude): array
    {
        $query = http_build_query(['format' => 'json', 'lat' => $this->coordinate($latitude), 'lon' => $this->coordinate($longitude), 'zoom' => 18]);
        try {
            $client = ($this->client)();
            $response = $client->request('GET', $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $query, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'application/json'],
            ]);
            if ($response->getStatusCode() !== 200) {
                return ['status' => 'unavailable'];
            }
            $place = json_decode(BoundedBody::read($client, $response, self::MAX_BYTES), true);
        } catch (\Throwable $e) {
            $this->warn('the lookup failed (' . $e::class . ')');

            return ['status' => 'unavailable'];
        }
        if (!is_array($place)) {
            return ['status' => 'unavailable'];
        }
        $display = $this->text($place['display_name'] ?? null);
        $name = '';
        if (is_array($place['address'] ?? null)) {
            foreach ($place['address'] as $part) {
                $name = $this->text($part);
                break;
            }
        }
        if ($display === '' && $name === '') {
            return ['status' => 'unavailable'];
        }

        return ['status' => 'ok', 'name' => $name, 'display_name' => $display];
    }

    /**
     * The position of the first place the search found.
     *
     * @param  string $endpoint The search address to ask
     * @param  string $query    The words to search for
     * @return array{status: string, latitude?: float, longitude?: float, name?: string, display_name?: string} `ok` with the position and names, or
     *                                                                                                       `unavailable` when nothing usable was found
     */
    private function find(string $endpoint, string $query): array
    {
        $parameters = http_build_query(['format' => 'json', 'q' => $query, 'limit' => 1]);
        try {
            $client = ($this->client)();
            $response = $client->request('GET', $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . $parameters, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'application/json'],
            ]);
            if ($response->getStatusCode() !== 200) {
                return ['status' => 'unavailable'];
            }
            $places = json_decode(BoundedBody::read($client, $response, self::MAX_BYTES), true);
        } catch (\Throwable $e) {
            $this->warn('the search failed (' . $e::class . ')');

            return ['status' => 'unavailable'];
        }
        $place = is_array($places) && is_array($places[0] ?? null) ? $places[0] : null;
        $latitude = $place === null ? null : $this->degrees($place['lat'] ?? null, 90);
        $longitude = $place === null ? null : $this->degrees($place['lon'] ?? null, 180);
        if ($latitude === null || $longitude === null) {
            return ['status' => 'unavailable'];
        }

        return ['status' => 'ok', 'latitude' => $latitude, 'longitude' => $longitude, 'name' => $this->text($place['name'] ?? null), 'display_name' => $this->text($place['display_name'] ?? null)];
    }

    /**
     * A latitude or longitude another server sent: a finite number within the range, to six decimal places (about a tenth of a metre), else null.
     *
     * @param  mixed $value The value the server sent
     * @param  int   $limit The largest absolute value allowed (90 for a latitude, 180 for a longitude)
     * @return float|null The number in degrees, or null when it is not a number in range
     */
    private function degrees(mixed $value, int $limit): ?float
    {
        if (!(is_string($value) || is_int($value) || is_float($value)) || !is_numeric($value) || !is_finite((float) $value) || abs((float) $value) > $limit) {
            return null;
        }

        return round((float) $value, 6);
    }

    /**
     * @param  array<mixed> $found a kept or fresh answer, which is checked before it is returned
     * @return array{status: string, latitude?: float, longitude?: float, name?: string, display_name?: string} The answer with only the keys it may have and
     *                                                                                                       their values cleaned; `unavailable` when it is not valid
     */
    private function answer(array $found): array
    {
        if (($found['status'] ?? '') === 'busy' || ($found['status'] ?? '') === 'off') {
            return ['status' => (string) $found['status']];
        }
        if (($found['status'] ?? '') === 'ok') {
            $answer = ['status' => 'ok', 'name' => $this->text($found['name'] ?? null), 'display_name' => $this->text($found['display_name'] ?? null)];
            if (array_key_exists('latitude', $found)) {
                $latitude = $this->degrees($found['latitude'], 90);
                $longitude = $this->degrees($found['longitude'] ?? null, 180);
                if ($latitude === null || $longitude === null) {
                    return ['status' => 'unavailable'];
                }
                $answer = ['status' => 'ok', 'latitude' => $latitude, 'longitude' => $longitude] + $answer;
            }

            return $answer;
        }

        return ['status' => 'unavailable'];
    }

    /**
     * A value from another server as text: a string only, with control characters and text-direction overrides taken out, cut to a length.
     *
     * @param  mixed $value The value the server sent
     * @return string The cleaned text, empty when the value is not a string
     */
    private function text(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = (string) preg_replace('~[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u', '', $value);

        return trim(mb_substr($value, 0, self::MAX_TEXT));
    }

    /**
     * A coordinate as the server is asked it: at most four decimals, no trailing zeros.
     */
    private function coordinate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * Logs a warning about the lookup, the first time only in a request.
     */
    private function warn(string $why): void
    {
        if ($this->warned) {
            return;
        }
        $this->warned = true;
        try {
            ($this->logger)()->warning('Place lookup: ' . $why);
        } catch (\Throwable) {
            // a logger that is not there changes nothing
        }
    }
}
