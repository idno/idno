<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Profile;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The small picture a website gives itself (its favicon), for the links on a member's profile: fetched by the site, once, through the remote client, and
 * kept in the site's cache, so that a visitor's browser asks the site for it and never the other website.
 *
 * A site is fetched as `<scheme>://<host>[:port]/`: the first `<link rel="icon">` (then `apple-touch-icon`) of its home page that is a picture, then
 * `/favicon.ico`. A picture is kept only when it is at most MAX_ICON_BYTES and is a PNG, GIF, JPEG, WebP or ICO image by its own bytes (never an SVG, which
 * can hold a script, and never by what the other server says it is). A picture is kept for a week; a site that has none, or that could not be fetched, is
 * remembered as having none for a day (ten minutes when it did not answer or answered with a server error), so that it is not asked again at every
 * view. All the fetches for one site stop after DEADLINE_SECONDS.
 */
final class LinkIcons
{
    /** The largest picture kept */
    public const MAX_ICON_BYTES = 102400;

    /** The most of a home page read for its icon links */
    public const MAX_PAGE_BYTES = 262144;

    public const KEEP_ICON_SECONDS = 604800;

    public const KEEP_NONE_SECONDS = 86400;

    /** How long a site that could not be reached (a timeout, a server error) is remembered as having no icon */
    public const KEEP_FAILED_SECONDS = 600;

    /** The widest and tallest picture kept, in pixels */
    public const MAX_ICON_PIXELS = 1024;

    /** The most time all the fetches for one site may take, in seconds */
    private const DEADLINE_SECONDS = 8.0;

    private const TYPES = [
        IMAGETYPE_PNG => 'image/png',
        IMAGETYPE_GIF => 'image/gif',
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_WEBP => 'image/webp',
        IMAGETYPE_ICO => 'image/vnd.microsoft.icon',
    ];

    /** Whether a fetch for the site being asked about failed for a reason that may pass (no answer, a server error) */
    private bool $failed = false;

    /**
     * @param \Closure(): HttpClientInterface $remoteClient the remote client, fetched at each fetch (it is not shared: its DNS cache must not outlive a fetch)
     * @param CacheItemPoolInterface          $cache        the cache pool the fetched icons (and the sites found to have none) are kept in
     * @param \Closure(): LoggerInterface     $logger       the site's logger, fetched when something is logged: it needs the legacy application
     */
    public function __construct(
        #[AutowireServiceClosure('idno.http_client.remote')]
        private readonly \Closure $remoteClient,
        private readonly CacheItemPoolInterface $cache,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
    )
    {
    }

    /**
     * The icon of the site at an origin (`https://werd.io`, `http://example.org:8080`): from the cache, else fetched and kept. Null when the site has none
     * the profile may show.
     *
     * @param string $origin The site's scheme, host and port, with no path
     * @return array{type: string, bytes: string}|null The image type and the bytes of the icon, or null when the site has none to show
     */
    public function icon(string $origin): ?array
    {
        $key = 'idno_link_icon_' . sha1($origin);
        try {
            $item = $this->cache->getItem($key);
        } catch (\Psr\Cache\InvalidArgumentException) {
            return null;
        }
        if ($item->isHit()) {
            return self::fromCache($item->get());
        }

        $this->failed = false;
        $icon = $this->fetch($origin);
        $item->set($icon ?? ['none' => true]);
        $item->expiresAfter($icon !== null ? self::KEEP_ICON_SECONDS : ($this->failed ? self::KEEP_FAILED_SECONDS : self::KEEP_NONE_SECONDS));
        $this->cache->save($item);

        return $icon;
    }

    /**
     * The type of a picture by its own bytes, when it is one the profile shows (at most MAX_ICON_PIXELS wide and tall); null for anything else.
     *
     * @param string $bytes The bytes of the picture to inspect
     * @return string|null The image type (such as `image/png`), or null when the bytes are no picture the profile shows
     */
    public static function imageType(string $bytes): ?string
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_ICON_BYTES) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        if (!is_array($size) || $size[0] < 1 || $size[1] < 1 || $size[0] > self::MAX_ICON_PIXELS || $size[1] > self::MAX_ICON_PIXELS) {
            return null;
        }

        return self::TYPES[$size[2]] ?? null;
    }

    /**
     * The addresses of the icons a home page names, best first, at most three: the first two `<link>`s whose `rel` has the word `icon` (and are not
     * SVG), then the first `apple-touch-icon`, made absolute against the page's own address (or its `<base href>`); only http and https addresses.
     *
     * @param string $html The source of the home page
     * @param string $base The address of the page, which relative addresses are read against unless the page has a `<base href>`
     * @return list<string> The icon addresses, best first; empty when the page names none
     */
    public static function iconLinks(string $html, string $base): array
    {
        if (trim($html) === '') {
            return [];
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        foreach ($document->getElementsByTagName('base') as $element) {
            $declared = self::absolute(trim($element->getAttribute('href')), $base);
            if ($declared !== null) {
                $base = $declared;
            }
            break;
        }

        $icons = [];
        $touch = [];
        foreach ($document->getElementsByTagName('link') as $link) {
            $words = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
            $href = trim($link->getAttribute('href'));
            if ($href === '' || strtolower(trim($link->getAttribute('type'))) === 'image/svg+xml' || preg_match('/\.svgz?(?:[?#]|\z)/i', $href) === 1) {
                continue;
            }
            $address = self::absolute($href, $base);
            if ($address === null) {
                continue;
            }
            if (in_array('icon', $words, true)) {
                $icons[] = $address;
            } elseif (in_array('apple-touch-icon', $words, true) || in_array('apple-touch-icon-precomposed', $words, true)) {
                $touch[] = $address;
            }
        }

        return array_values(array_unique([...array_slice(array_values(array_unique($icons)), 0, 2), ...array_slice($touch, 0, 1)]));
    }

    /**
     * An address as a page at `$base` means it: an absolute http or https address as it is, a scheme-relative one with the page's scheme, a path from the
     * page's origin or its directory. Null for any other scheme (`data:`, `javascript:`) or a base that is not an http or https address.
     *
     * @param string $href The address as the page wrote it
     * @param string $base The address of the page
     * @return string|null The absolute http or https address, or null when the address or the base has another scheme
     */
    public static function absolute(string $href, string $base): ?string
    {
        $parts = parse_url($base);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }
        $origin = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (preg_match('~^([a-z][a-z0-9+.-]*):~i', $href, $match) === 1) {
            return in_array(strtolower($match[1]), ['http', 'https'], true) ? $href : null;
        }
        if (str_starts_with($href, '//')) {
            return $scheme . ':' . $href;
        }
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        $path = $parts['path'] ?? '/';
        if ($href === '' || $href[0] === '#') {
            return $origin . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
        }
        if ($href[0] === '?') {
            return $origin . $path . $href;
        }
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        return $origin . ($directory === '' ? '/' : $directory) . $href;
    }

    /**
     * The first picture that is an image among the icons the site's home page names and its `/favicon.ico`; null when there is none or
     * the time ran out.
     *
     * @param string $origin The site's scheme, host and port, with no path
     * @return array{type: string, bytes: string}|null the image type and the bytes of the picture
     */
    private function fetch(string $origin): ?array
    {
        $client = ($this->remoteClient)();
        $deadline = microtime(true) + self::DEADLINE_SECONDS;

        $candidates = [];
        $page = $this->get($client, $origin . '/', self::MAX_PAGE_BYTES);
        if ($page !== null) {
            $candidates = self::iconLinks($page['body'], $page['url']);
        }
        $candidates[] = $origin . '/favicon.ico';

        foreach (array_unique($candidates) as $address) {
            if (microtime(true) > $deadline) {
                $this->failed = true;

                return null;
            }
            $picture = $this->get($client, $address, self::MAX_ICON_BYTES);
            $type = $picture !== null ? self::imageType($picture['body']) : null;
            if ($type !== null) {
                return ['type' => $type, 'bytes' => $picture['body']];
            }
        }

        return null;
    }

    /**
     * The body of a successful answer to a GET, and the address that answered (after redirects); null for any other answer, a body over the limit, or a
     * failure of the fetch (logged at debug level, by its class only).
     *
     * @param HttpClientInterface $client The client to fetch with
     * @param string $address The address to fetch
     * @param int $limit The most bytes of the body to read; a page is cut at the limit, a picture over it is refused
     * @return array{body: string, url: string}|null The body and the address that answered, or null when there is no usable answer
     */
    private function get(HttpClientInterface $client, string $address, int $limit): ?array
    {
        try {
            $response = $client->request('GET', $address, [
                'timeout' => 3,
                'max_duration' => 6,
                'max_redirects' => 3,
                'headers' => ['Accept' => 'text/html, image/*;q=0.9, */*;q=0.5'],
            ]);
            $status = $response->getStatusCode();
            if ($status !== 200) {
                $this->failed = $this->failed || $status >= 500 || $status === 429;
                $response->cancel();

                return null;
            }
            // A page is read up to the limit, whatever its length (its icon links are at the top); a picture over the limit is not read at all
            $page = $limit === self::MAX_PAGE_BYTES;
            $length = $response->getHeaders(false)['content-length'][0] ?? null;
            if (!$page && $length !== null && (int) $length > $limit) {
                $response->cancel();

                return null;
            }
            $body = '';
            foreach ($client->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (strlen($body) > $limit) {
                    $response->cancel();

                    return $page ? ['body' => substr($body, 0, $limit), 'url' => (string) $response->getInfo('url')] : null;
                }
            }

            return ['body' => $body, 'url' => (string) $response->getInfo('url')];
        } catch (ExceptionInterface $e) {
            $this->failed = true;
            ($this->logger)()->debug('A profile link icon could not be fetched: ' . $e::class);

            return null;
        }
    }

    /**
     * @param mixed $value What the cache held for the site
     * @return array{type: string, bytes: string}|null the kept icon; null when the value is not one, or its bytes are not of the type it names
     */
    private static function fromCache(mixed $value): ?array
    {
        if (!is_array($value) || !is_string($value['bytes'] ?? null) || !is_string($value['type'] ?? null)) {
            return null;
        }

        return self::imageType($value['bytes']) === $value['type'] ? ['type' => $value['type'], 'bytes' => $value['bytes']] : null;
    }
}
