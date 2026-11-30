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

    public const FOUND_SECONDS = 30 * 86400;

    public const FAILED_SECONDS = 600;

    public const MIN_SECONDS_BETWEEN_REQUESTS = 1;

    public const TIMEOUT_SECONDS = 4.0;

    public const MAX_BYTES = 65536;

    public const MAX_TEXT = 300;

    private const GATE_KEY = 'idno_geocoder_gate';

    private bool $warned = false;

    /**
     * @param \Closure(): HttpClientInterface    $client
     * @param \Closure(): CacheItemPoolInterface $pool
     * @param \Closure(): LoggerInterface        $logger
     */
    public function __construct(
        private readonly Geocoding $geocoding,
        #[AutowireServiceClosure(HttpClientInterface::class)]
        private readonly \Closure $client,
        #[AutowireServiceClosure(CacheItemPoolInterface::class)]
        private readonly \Closure $pool,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
    )
    {
    }

    /**
     * The place at a position. `status` is `ok` (with `name` and `display_name`), `off` (no lookup is configured, or none can be made), `busy` (a lookup
     * was made a moment ago: try again) or `unavailable` (the server gave no place). The position must already be a valid latitude and longitude.
     *
     * @return array{status: string, name?: string, display_name?: string}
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

        try {
            $pool = ($this->pool)();
            $kept = $pool->getItem($key);
            if ($kept->isHit() && is_array($kept->get()) && is_string($kept->get()['status'] ?? null)) {
                return $this->answer($kept->get());
            }
            if (!$this->mayAsk($pool)) {
                return ['status' => $this->gateIsKept($pool) ? 'busy' : 'off'];
            }
        } catch (\Throwable $e) {
            $this->warn('the cache could not be used (' . $e::class . ')');

            return ['status' => 'off'];
        }

        $found = $this->ask($endpoint, $latitude, $longitude);
        try {
            $kept->set($found)->expiresAfter($found['status'] === 'ok' ? self::FOUND_SECONDS : self::FAILED_SECONDS);
            $pool->save($kept);
        } catch (\Throwable) {
            // a pool that cannot be written to only means the next request asks again (after a second)
        }

        return $this->answer($found);
    }

    /**
     * The address to ask: the setting, or the public server's while it is not set; null when the lookup is off (the setting is empty) or the setting is not
     * a web address.
     */
    private function endpoint(): ?string
    {
        $setting = $this->geocoding->endpoint();
        $url = $setting === null ? self::DEFAULT_ENDPOINT : trim($setting);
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
            $this->warn('the geocoder_url setting is not a plain web address, so the place lookup is off');

            return null;
        }

        return $url;
    }

    /**
     * Takes the one place a second: false when another lookup was made less than a second ago, or when this site's cache cannot keep the count (the pool
     * answers a miss for what was just saved).
     */
    private function mayAsk(CacheItemPoolInterface $pool): bool
    {
        $gate = $pool->getItem(self::GATE_KEY);
        if ($gate->isHit()) {
            return false;
        }
        $pool->save($gate->set(1)->expiresAfter(self::MIN_SECONDS_BETWEEN_REQUESTS));

        return $this->gateIsKept($pool);
    }

    private function gateIsKept(CacheItemPoolInterface $pool): bool
    {
        return $pool->getItem(self::GATE_KEY)->isHit();
    }

    /**
     * @return array{status: string, name?: string, display_name?: string}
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
     * @param array<mixed> $found
     *
     * @return array{status: string, name?: string, display_name?: string}
     */
    private function answer(array $found): array
    {
        if (($found['status'] ?? '') === 'ok') {
            return ['status' => 'ok', 'name' => $this->text($found['name'] ?? null), 'display_name' => $this->text($found['display_name'] ?? null)];
        }

        return ['status' => 'unavailable'];
    }

    /** A value from another server as text: a string only, with control characters and text-direction overrides taken out, cut to a length. */
    private function text(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = (string) preg_replace('~[\p{Cc}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]~u', '', $value);

        return trim(mb_substr($value, 0, self::MAX_TEXT));
    }

    private function coordinate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.') ?: '0';
    }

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
