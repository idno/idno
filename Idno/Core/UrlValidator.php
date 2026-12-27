<?php

namespace Idno\Core;

/**
 * Checks addresses before the site prints them or fetches them.
 *
 * Two jobs. To prevent Server-Side Request Forgery (SSRF), isSafeUrl() and safeAddresses() say
 * whether an address may be fetched. To keep a `javascript:` address out of a link, httpUrl(),
 * linkUrl() and hubUrl() say whether an address may be printed. Every method is static.
 *
 * A URL that was supplied by a remote party (webmention sources, ActivityPub
 * actors, Micropub media URLs, etc) must pass isSafeUrl() before it is fetched,
 * and so must every URL it redirects to: fetch it with Webservice::safeSend(),
 * which does both.
 */
class UrlValidator
{
    /**
     * What httpUrl() accepts: "http://", "https://" or "//", then a host that does not
     * begin with a slash or a backslash, and no character anywhere that a URL cannot
     * contain.
     *
     * This is a nowdoc, so the regular expression engine reads exactly what is written
     * here: each backslash below is one backslash of the expression. (In a quoted PHP
     * string "\\" is a single backslash. Written that way, a "\s" in this pattern once
     * reached the engine as a backslash and the letter s, and every host that begins
     * with "s" was refused.)
     *
     *   (?![/\\])           the host does not begin with a slash or a backslash
     *   ["<>`]              a double quote, an angle bracket, a backtick
     *   [\x00-\x20\x7f]     white space and control characters
     */
    private const RELATIVE_URL_PATTERN = <<<'PATTERN'
~^(?![a-zA-Z][a-zA-Z0-9+.\-]*:)(?!//)[^"<>\\\x00-\x20\x7f]*$~D
PATTERN;

    private const HTTP_URL_PATTERN = <<<'PATTERN'
~^(?:https?:)?//(?![/\\])[^"<>`\x00-\x20\x7f]+$~iD
PATTERN;

    /**
     * Check whether a URL is safe for server-side fetching. This looks the host up in DNS,
     * so it can be slow, and it logs a warning with the reason when it refuses.
     * Blocks non-HTTP schemes, embedded credentials, and any host that is,
     * or resolves to, a loopback, private, link-local or reserved address.
     *
     * This checks one URL. A redirect from it can lead anywhere, so fetch the URL
     * with \Idno\Core\Webservice::safeSend(), which checks every hop.
     *
     * @param mixed $url The URL to validate
     * @return bool True if the URL is safe to fetch
     */
    public static function isSafeUrl($url): bool
    {
        return !empty(self::safeAddresses($url));
    }

    /**
     * The URL, if it may be printed as the address of a link or an image, or an
     * empty string if it may not.
     *
     * Use this for an address that somebody else supplied (a webmention, a fetched
     * page, a post): a browser runs a "javascript:" address when it is followed. Only
     * http and https addresses are accepted (and "//host/..." ones, which take the
     * scheme of the page), and none that holds white space, a control character, a
     * double quote, an angle bracket or a backtick, which a URL cannot contain. The
     * host cannot begin with a slash or a backslash (browsers read "\" as "/" there,
     * so there would be no host).
     *
     * This does not escape anything: print the result with htmlspecialchars(). And it
     * does not make the URL safe to fetch: see isSafeUrl().
     *
     * @param mixed $url The URL to check
     * @return string The URL, without surrounding white space, or ''
     */
    public static function httpUrl($url): string
    {
        if (!is_string($url)) {
            return '';
        }
        $url = trim($url);
        if (preg_match(self::HTTP_URL_PATTERN, $url) !== 1) {
            return '';
        }

        return $url;
    }

    /**
     * The address of a WebSub hub, which is written into a `Link` header and into the head of every page and feed, and asked by the server when a post is
     * published. Accepted: an http(s) address as httpUrl() accepts it, written with its scheme (not "//host"), with no white space around it and nothing in it
     * that a header's `<...>` or an attribute could not hold (white space, a control character, `<`, `>`, `"` or a backtick), of at most
     * `HUB_MAX_LENGTH` bytes. Refused: user information (`https://user:password@hub/` would be printed to every visitor), and any other value. A private
     * or local address (`http://127.0.0.1:8000/`, `https://192.168.1.10/`) IS accepted, on purpose: the hub is an address the administrator configured, and
     * the site's own client pings it; only an address a remote party supplied goes through the remote client.
     *
     * @param mixed $url The address
     * @return string The address, or ''
     */
    public static function hubUrl($url): string
    {
        $checked = self::httpUrl($url);

        return $checked !== ''
            && $checked === $url
            && strlen($checked) <= self::HUB_MAX_LENGTH
            && preg_match('~^https?://~i', $checked) === 1
            && preg_match('~^https?://[^/?#]*@~i', $checked) !== 1 ? $checked : '';
    }

    /** The longest hub address accepted, in bytes. */
    public const HUB_MAX_LENGTH = 2000;

    /**
     * The address of an action link: an http(s) address as httpUrl() accepts it, or one relative to the site (no scheme, not
     * "//", none of the characters that end an attribute or start a tag, no backslash); '' for any other. The one rule of
     * `forms/link` (both looks) and of the `action_link()` Twig function.
     *
     * @param mixed $url The address
     * @return string The address, or ''
     */
    public static function linkUrl($url): string
    {
        $checked = self::httpUrl($url);
        if ($checked !== '' || !is_string($url)) {
            return $checked;
        }

        return preg_match(self::RELATIVE_URL_PATTERN, $url) === 1 ? $url : '';
    }

    /**
     * The IP addresses that the host of a URL resolves to, if the URL is safe for
     * server-side fetching (see isSafeUrl()). A caller that connects to one of these
     * addresses, instead of looking the name up again, cannot be moved to a private
     * address between the check and the fetch.
     *
     * @param mixed $url The URL to validate
     * @return string[] The addresses, or an empty array if the URL is not safe to fetch
     */
    public static function safeAddresses($url): array
    {
        if (!is_string($url) || $url === '') {
            return [];
        }

        // Must be a valid URL
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            self::reject('Invalid URL', $url);
            return [];
        }

        $parts = parse_url($url);

        // Only allow http and https schemes
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true)) {
            self::reject('Non-HTTP scheme', $url);
            return [];
        }

        // Must have a host, and must not smuggle credentials
        $host = $parts['host'] ?? '';
        if ($host === '') {
            self::reject('Missing host', $url);
            return [];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            self::reject('Embedded credentials', $url);
            return [];
        }

        $ips = self::resolveHost($host);
        if (empty($ips)) {
            self::reject('Unresolvable host', $url);
            return [];
        }

        // Every address the host resolves to must be public
        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                self::reject('Private/reserved IP (' . $ip . ')', $url);
                return [];
            }
        }

        return $ips;
    }

    /**
     * Is this IP address publicly routable? (ie not loopback, private,
     * link-local, carrier-grade NAT or otherwise reserved). An IPv4 address written inside
     * an IPv6 one (`::ffff:127.0.0.1`) is judged as the IPv4 address.
     *
     * @param string $ip IPv4 or IPv6 address
     * @return bool True when the address is publicly routable; false when it is reserved or is not an IP address at all
     */
    public static function isPublicIp(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }

        // Unwrap IPv4 addresses embedded in IPv6 (::ffff:127.0.0.1, ::127.0.0.1)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            if ($packed !== false && strlen($packed) === 16) {
                $prefix = substr($packed, 0, 12);
                if ($prefix === str_repeat("\0", 10) . "\xff\xff" || $prefix === str_repeat("\0", 12)) {
                    $embedded = inet_ntop(substr($packed, 12));
                    // ::  and ::1 are covered by the reserved-range check below
                    if ($embedded !== false && !in_array($ip, ['::', '::1'], true)) {
                        return self::isPublicIp($embedded);
                    }
                }
            }
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        // Carrier-grade NAT range (100.64.0.0/10), which the filter flags above don't cover
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === (ip2long('100.64.0.0') & 0xFFC00000)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve a URL host to every IP address it points at, IPv4 and IPv6. A literal address
     * is returned as it is. An empty array means the name did not resolve.
     *
     * @param string $host Hostname, IPv4 literal or bracketed IPv6 literal
     * @return string[] The IP addresses the host points at
     */
    protected static function resolveHost(string $host): array
    {
        // IPv6 literals arrive bracketed from parse_url()
        $literal = trim($host, '[]');
        if (filter_var($literal, FILTER_VALIDATE_IP)) {
            return [$literal];
        }

        $ips = [];

        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            $ips = $ipv4;
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Logs why an address was refused.
     *
     * @param string $reason What was wrong with the address
     * @param string $url    The address that was refused
     */
    private static function reject(string $reason, string $url): void
    {
        Idno::site()->logging()->warning('UrlValidator: ' . $reason . ' rejected: ' . $url);
    }
}
