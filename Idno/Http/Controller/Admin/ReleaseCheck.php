<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Http\Client\BoundedBody;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Whether a newer Idno exists. The site asks the project's published version file at most once in twelve hours (a failed ask is kept for an hour, so
 * a blocked or offline site does not try on every page), never while a page is being drawn (the administration pages ask for it in a request of their
 * own, after the page has drawn), and sends nothing but the request itself. The answer is kept in the site's one cache pool; a site whose cache is
 * switched off asks each time.
 *
 * The address is one the site chose, so it is fetched with the SITE client, with a short limit on time and size and no redirect. What comes back is
 * never trusted: only a value in the format of the version file is kept (`ReleaseVersion::parse()`).
 */
final class ReleaseCheck
{
    public const ADDRESS = 'https://raw.githubusercontent.com/idno/idno/master/version.idno';

    /** The cache key: fixed, and no host name (the HSTS entries are keyed by one) or hash (the login throttle's are) can equal it. */
    public const KEY = 'idno_latest_release';

    public const LIFETIME = 12 * 3600;

    public const FAILURE_LIFETIME = 3600;

    public const TIMEOUT_SECONDS = 3.0;

    public const MAX_BYTES = 512;

    private bool $warned = false;

    /**
     * @param \Closure(): HttpClientInterface $client
     * @param \Closure(): CacheItemPoolInterface $pool
     * @param \Closure(): LoggerInterface $logger
     */
    public function __construct(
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
     * The newest release, from the pool or from the project; null when it could not be found out.
     *
     * @return array{version: string, build: ?string}|null
     */
    public function latest(): ?array
    {
        $item = null;
        try {
            $item = ($this->pool)()->getItem(self::KEY);
            if ($item->isHit()) {
                $kept = $item->get();
                if (is_array($kept) && array_key_exists('release', $kept)) {
                    return $this->valid($kept['release']);
                }
            }
        } catch (\Throwable) {
            $item = null;
        }

        $release = $this->fetch();

        if ($item !== null) {
            try {
                $item->set(['release' => $release])->expiresAfter($release === null ? self::FAILURE_LIFETIME : self::LIFETIME);
                ($this->pool)()->save($item);
            } catch (\Throwable) {
                // a pool that cannot be written to only means the next page asks again
            }
        }

        return $release;
    }

    /**
     * What the script on the About page and the admin home reads: the installed version, the latest (a string, or null) and whether it is newer (null
     * when the latest could not be found out).
     *
     * @return array{installed: string, latest: ?string, newer: ?bool}
     */
    public function answer(string $installedVersion, string $installedBuild): array
    {
        $latest = $this->latest();
        if ($latest === null) {
            return ['installed' => $installedVersion, 'latest' => null, 'newer' => null];
        }

        return ['installed' => $installedVersion, 'latest' => $latest['version'], 'newer' => ReleaseVersion::isNewer($installedVersion, $installedBuild, $latest)];
    }

    /** @return array{version: string, build: ?string}|null */
    private function valid(mixed $release): ?array
    {
        if (!is_array($release)) {
            return null;
        }

        return ReleaseVersion::parse("version = '" . (string) ($release['version'] ?? '') . "'\n" . (isset($release['build']) ? 'build = ' . $release['build'] . "\n" : ''));
    }

    /** @return array{version: string, build: ?string}|null */
    private function fetch(): ?array
    {
        try {
            $client = ($this->client)();
            $response = $client->request('GET', self::ADDRESS, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'text/plain'],
            ]);
            if ($response->getStatusCode() !== 200) {
                return $this->failed('the answer was not a success');
            }
            $release = ReleaseVersion::parse(BoundedBody::read($client, $response, self::MAX_BYTES));

            return $release ?? $this->failed('the answer was not a version');
        } catch (\Throwable $e) {
            return $this->failed($e::class);
        }
    }

    private function failed(string $why): null
    {
        if (!$this->warned) {
            $this->warned = true;
            try {
                ($this->logger)()->warning('Could not check for a newer version of Idno: ' . $why);
            } catch (\Throwable) {
                // a logger that is not there changes nothing
            }
        }

        return null;
    }
}
