<?php

declare(strict_types=1);

namespace Idno\Identity;


/**
 * The addresses that are this site's: the one it is served at now, and those it was served at before (the boot setting `previous_addresses`, in
 * `config.ini` or `IDNO_PREVIOUS_ADDRESSES`: a list, or one comma-separated string). It is the one rule for "is this address ours?"; `RecordResolver` and the
 * webmention targets ask it.
 *
 * An address is the site's when it is on one of them: either scheme, the host as written (any letter case, one trailing dot; `www.` is not folded away and a
 * subdomain is another site), its port the address's port (the scheme's default when the address names none), and, for a site served from a directory, under
 * that directory (`/blog/` holds `/blog/x`, not `/blogger/x`). An address with user information, a control character or a dot segment is no address of the site's
 * (`TargetHosts`).
 *
 * A value object, not a service: it is built from the boot configuration and the site's current address.
 */
final class SiteAddresses
{
    /** The longest entry of the setting kept in an error message. */
    private const SHOWN = 100;

    private readonly TargetHosts $hosts;

    private readonly TargetHosts $currentHosts;

    private readonly string $current;

    /** @var list<string> */
    private readonly array $all;

    /**
     * @param string       $current  the address the site is served at now: absolute, http or https, with its path (empty when the site has none)
     * @param list<string> $previous the addresses it was served at before, as `previousFromConfig()` gives them
     */
    public function __construct(string $current, array $previous)
    {
        $all = [];
        foreach ([$current, ...$previous] as $address) {
            $address = self::withTrailingSlash($address);
            if (preg_match('#^https?://#i', $address) === 1 && !in_array($address, $all, true)) {
                $all[] = $address;
            }
        }
        $this->all = $all;
        $this->current = $current;
        $this->hosts = new TargetHosts($current, $previous);
        $this->currentHosts = new TargetHosts($current);
    }

    /**
     * @param array<string, mixed> $bootConfig the boot configuration (`BootConfig::all()`)
     * @param string               $currentUrl the address the site is served at now
     *
     * @return self the site's addresses: the current one and the previous ones the configuration names
     *
     * @throws \LogicException for an entry of `previous_addresses` that is not an absolute http or https address
     */
    public static function fromBootConfig(array $bootConfig, string $currentUrl): self
    {
        return new self($currentUrl, self::previousFromConfig($bootConfig));
    }

    /**
     * The entries of the setting `previous_addresses`: a list, or a comma-separated string, trimmed, empty entries dropped, each given a trailing slash. Each is an
     * absolute http or https address with a host, and no user information, query, fragment, control character, space or dot segment.
     *
     * @param array<string, mixed> $bootConfig the boot configuration (`BootConfig::all()`)
     *
     * @return list<string> the previous addresses, each with its trailing slash
     *
     * @throws \LogicException for an entry that is none of those: the boot stops, as it does for a `trusted_proxies` entry
     */
    public static function previousFromConfig(array $bootConfig): array
    {
        $value = $bootConfig['previous_addresses'] ?? null;
        if (is_string($value)) {
            $value = explode(',', $value);
        }
        if ($value === null || $value === []) {
            return [];
        }
        if (!is_array($value)) {
            throw new \LogicException(self::refusal(get_debug_type($value)));
        }

        $entries = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                throw new \LogicException(self::refusal(get_debug_type($entry)));
            }
            $entry = trim($entry);
            if ($entry === '') {
                continue;
            }
            if (!self::isAddress($entry)) {
                throw new \LogicException(self::refusal($entry));
            }
            $entries[] = self::withTrailingSlash($entry);
        }

        return array_values(array_unique($entries));
    }

    /**
     * The path of the address under the site's address it is on, as the site's own router sees it: it starts with `/`, and is `/` for the site's address itself.
     * Null when the address is on none of the site's addresses. The query and the fragment are not part of it.
     *
     * @param string $address The address to look up, in any spelling the site's hosts allow
     *
     * @return string|null The path under the site's address (starting with `/`), or null when the address is on none of the site's addresses
     */
    public function pathOn(string $address): ?string
    {
        $located = $this->hosts->locate($address);
        if ($located === null) {
            return null;
        }
        $path = substr($located['path'], strlen($located['directory']));

        return $path === '' ? '/' : $path;
    }

    /**
     * The same address, as the parts a request for it is made of (`TargetHosts::locate()`), when it is on one of the site's addresses.
     *
     * @param string $address The address to look up
     *
     * @return array{scheme: string, host: string, port: int|null, path: string, query: string|null, directory: string}|null The scheme, host, port, path, query and directory of the address, or null when it is on none of the site's addresses
     */
    public function locate(string $address): ?array
    {
        return $this->hosts->locate($address);
    }

    /**
     * The same, for an address the site was served at before, as the address it has now: the current address's scheme, host, port and directory, and the path under
     * the site. The site's own router knows only the directory it is served from now, so this is the address to route (`/blog/s/abc` of a site once served from
     * `/blog/` is `/s/abc` of one served from `/`). An address on the current address is as `locate()` gives it.
     *
     * @param string $address The address to look up, possibly one the site was served at before
     *
     * @return array{scheme: string, host: string, port: int|null, path: string, query: string|null, directory: string}|null The parts as `locate()` gives them, rewritten onto the current address; null when the address is on none of the site's addresses
     */
    public function locateOnCurrent(string $address): ?array
    {
        $located = $this->hosts->locate($address);
        if ($located === null || $this->currentHosts->locate($address) !== null) {
            return $located;
        }
        $current = $this->currentHosts->locate($this->current);
        if ($current === null) {
            return $located;
        }
        $path = substr($located['path'], strlen($located['directory']));

        return ['scheme' => $current['scheme'], 'host' => $current['host'], 'port' => $current['port'], 'path' => $current['directory'] . ($path === '' ? '/' : $path), 'query' => $located['query'], 'directory' => $current['directory']];
    }

    /**
     * Whether the address is on the host of one of the site's addresses, in any spelling and whatever its scheme, port or path (`TargetHosts::isOnSiteHost()`).
     *
     * @param string $address The address to check
     *
     * @return bool True when the address is on the host of one of the site's addresses; false otherwise
     */
    public function isOnSiteHost(string $address): bool
    {
        return $this->hosts->isOnSiteHost($address);
    }

    /**
     * The site's addresses, the current one first, each with its trailing slash.
     *
     * @return list<string> The current address first, then the previous ones
     */
    public function all(): array
    {
        return $this->all;
    }

    /**
     * Whether an entry of the `previous_addresses` setting is an absolute http or https address with no query or fragment and a valid host.
     *
     * @param string $entry One entry of the setting
     */
    private static function isAddress(string $entry): bool
    {
        $parts = parse_url($entry);
        if (!is_array($parts) || isset($parts['query']) || isset($parts['fragment']) || str_contains($entry, '?') || str_contains($entry, '#')) {
            return false;
        }

        // (a valid host, no user information, control character or dot segment: the rules every address of the site is held to)
        return (new TargetHosts($entry))->locate($entry) !== null;
    }

    /**
     * An address with a trailing slash added when it lacks one.
     *
     * @param string $address An address; an empty one stays empty
     *
     * @return string The address ending in a slash
     */
    private static function withTrailingSlash(string $address): string
    {
        return $address === '' || str_ends_with($address, '/') ? $address : $address . '/';
    }

    /**
     * The log message for an unusable `previous_addresses` entry.
     *
     * @param string $entry The entry, shortened and cleaned of control characters in the message
     */
    private static function refusal(string $entry): string
    {
        $shown = \Idno\Http\Page\LogText::clean($entry, self::SHOWN);

        return 'The setting previous_addresses has an entry that is not an absolute http or https address: ' . $shown;
    }
}
