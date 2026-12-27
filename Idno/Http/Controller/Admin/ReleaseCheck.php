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
    public const ADDRESS = 'https://raw.githubusercontent.com/idno/idno/stable/version.idno';

    /** The cache key: fixed, and no host name (the HSTS entries are keyed by one) or hash (the login throttle's are) can equal it. */
    public const KEY = 'idno_latest_release';

    public const LIFETIME = 12 * 3600;

    public const FAILURE_LIFETIME = 3600;

    public const TIMEOUT_SECONDS = 3.0;

    public const MAX_BYTES = 512;

    private bool $warned = false;

    /**
     * @param \Closure(): HttpClientInterface $client Gives the HTTP client that fetches the version file, built only when a fetch is needed
     * @param \Closure(): CacheItemPoolInterface $pool Gives the cache pool that keeps the answer between page views
     * @param \Closure(): LoggerInterface $logger Gives the logger that records a failed check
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
     * @return array{version: string, build: ?string}|null The newest release's version and build (null when it has none), or null when it could not be found out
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
     * @param string $installedVersion The version of the running site
     * @param string $installedBuild The build of the running site
     *
     * @return array{installed: string, latest: ?string, newer: ?bool} The installed version, the latest version (null when unknown), and whether the latest is
     *                                                                  newer than the installed one (null when the latest is unknown)
     */
    public function answer(string $installedVersion, string $installedBuild): array
    {
        $latest = $this->latest();
        if ($latest === null) {
            return ['installed' => $installedVersion, 'latest' => null, 'newer' => null];
        }

        return ['installed' => $installedVersion, 'latest' => $latest['version'], 'newer' => ReleaseVersion::isNewer($installedVersion, $installedBuild, $latest)];
    }

    /**
     * Checks a release read back from the cache.
     *
     * @param mixed $release What the cache kept under `release`: a release array, or null for a check that failed
     *
     * @return array{version: string, build: ?string}|null The release when it is in the format of the version file, otherwise null
     */
    private function valid(mixed $release): ?array
    {
        if (!is_array($release)) {
            return null;
        }

        return ReleaseVersion::parse("version = '" . (string) ($release['version'] ?? '') . "'\n" . (isset($release['build']) ? 'build = ' . $release['build'] . "\n" : ''));
    }

    /**
     * Asks the project for the newest release's version file, without following redirects.
     *
     * @return array{version: string, build: ?string}|null The parsed release, or null when the request, the answer or its format failed
     */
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

    /**
     * Logs, once per request, that the check failed.
     *
     * @param string $why What went wrong, in words the maintainer reads
     *
     * @return null Always null, so a caller can return it as "no release found"
     */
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
