<?php

declare(strict_types=1);

namespace Idno\Identity;

/**
 * Which addresses are this site's, for a webmention aimed at one: those on the host of the site's address, and on no other (or on the host of an address the
 * site was served at before, when it names them). A value object built from the site's address; not a service.
 *
 * An address is the site's when:
 * - it holds no control character (a NUL, a tab, a line break) or space anywhere, no user information, and no `.` or `..` path segment;
 * - its scheme is http or https (either is accepted) and its host is the host of the site's address, compared ignoring case and ONE trailing dot, an
 *   internationalised name in its punycode form (with the `intl` extension; a name that cannot be turned into ASCII is no host). Not the `www.` or bare
 *   counterpart, not a subdomain, not a former domain;
 * - its port, explicit or its scheme's default, is the site's address's when that names a port that is not its scheme's default, else its scheme's default;
 * - for a site in a subdirectory (the site's address has a path), its path is under that directory.
 * A site whose address has no host has no address: nothing is the site's. With previous addresses, an address is the site's when it is on any of them by the
 * same rules (the current address first).
 */
final class TargetHosts
{
    private const HOSTNAME = '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/';

    /** @var list<array{host: string, port: int|null, directory: string}> the addresses the site is, the current one first */
    private array $sites = [];

    /**
     * Reads the hosts, ports and directories the site is served at.
     *
     * @param list<string> $previous the addresses the site was served at before (absolute http or https addresses)
     */
    public function __construct(string $siteUrl, array $previous = [])
    {
        foreach ([$siteUrl, ...$previous] as $url) {
            $site = parse_url($url);
            if (is_array($site) && !empty($site['host']) && in_array(strtolower($site['scheme'] ?? ''), ['http', 'https'], true) && ($host = self::normalise($site['host'])) !== null) {
                $port = $site['port'] ?? null;
                $this->sites[] = [
                    'host' => $host,
                    'port' => $port !== null && (int) $port !== self::defaultPort(strtolower($site['scheme'])) ? (int) $port : null,
                    'directory' => rtrim($site['path'] ?? '', '/'),
                ];
            }
        }
    }

    /**
     * Whether the address is on this site's host, in any spelling: whatever its scheme, port, path or form (a dot segment, an upper-case or punycode name, a
     * trailing dot). It is the rule for an address someone else wrote down and the site must not take for one of its own: an address `locate()` refuses
     * for its shape is still on the host. An address with no host, or a site with no address, is on no host.
     */
    public function isOnSiteHost(string $address): bool
    {
        if ($this->sites === []) {
            return false;
        }
        $parts = parse_url(trim($address));
        if (!is_array($parts) || empty($parts['host'])) {
            // (an address `parse_url()` cannot read is read by a browser as it likes: when it names the host anywhere, it is on it)
            if (is_array($parts)) {
                return false;
            }
            foreach ($this->sites as $site) {
                if (stripos($address, $site['host']) !== false) {
                    return true;
                }
            }

            return false;
        }
        $host = self::normalise($parts['host']);
        foreach ($this->sites as $site) {
            if ($host === $site['host']) {
                return true;
            }
        }

        return false;
    }

    /**
     * The address, when it is this site's: its scheme, host (as compared: lower case, punycode), explicit port, path and query, and the directory the site is
     * served from.
     *
     * @return array{scheme: string, host: string, port: int|null, path: string, query: string|null, directory: string}|null The address's parts (the port is null when it names none), or null when it is not the site's or has an unsafe shape
     */
    public function locate(string $target): ?array
    {
        // (`parse_url()` turns a control character into an underscore: an address that holds one is not the address it would be read as)
        if ($this->sites === [] || preg_match('/[\x00-\x20\x7f]/', $target) === 1) {
            return null;
        }
        $parts = parse_url($target);
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = self::normalise($parts['host']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $directory = null;
        foreach ($this->sites as $site) {
            if ($host === $site['host']
                && ($port ?? self::defaultPort($scheme)) === ($site['port'] ?? self::defaultPort($scheme))
                && ($site['directory'] === '' || $path === $site['directory'] || str_starts_with($path, $site['directory'] . '/'))
            ) {
                $directory = $site['directory'];
                break;
            }
        }
        if ($directory === null) {
            return null;
        }
        foreach (explode('/', $path) as $segment) {
            if (in_array(strtolower($segment), ['.', '..', '%2e', '.%2e', '%2e.', '%2e%2e'], true)) {
                return null;
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => $path, 'query' => isset($parts['query']) && $parts['query'] !== '' ? $parts['query'] : null, 'directory' => $directory];
    }

    /** Returns the port a scheme uses when an address names none: 443 for https, 80 otherwise. */
    private static function defaultPort(string $scheme): int
    {
        return $scheme === 'https' ? 443 : 80;
    }

    /**
     * A host as it is compared: lower case, without one trailing dot, an internationalised name in punycode. Null for what is no host name or IP address.
     */
    private static function normalise(string $host): ?string
    {
        $host = preg_replace('/\.$/', '', $host) ?? $host;
        if ($host === '') {
            return null;
        }
        if (preg_match('/[^\x00-\x7f]/', $host) !== 1) {
            $host = strtolower($host);
        }
        if (str_starts_with($host, '[')) {
            $inner = substr($host, 1, -1);

            return str_ends_with($host, ']') && filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . (inet_ntop((string) inet_pton($inner)) ?: $inner) . ']' : null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $host;
        }
        if (preg_match('/[^\x00-\x7f]/', $host) === 1) {
            if (!function_exists('idn_to_ascii')) {
                return null;
            }
            $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii === false) {
                return null;
            }
            $host = strtolower($ascii);
        }

        return preg_match(self::HOSTNAME, $host) === 1 ? $host : null;
    }
}
