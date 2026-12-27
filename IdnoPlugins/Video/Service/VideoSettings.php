<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Service;

use Idno\Config\SiteSettings;
use IdnoPlugins\Video\VideoUrl;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * The plugin's two stored settings: whether videos on open services (PeerTube, Loops), which run on any host, may be posted and played
 * (`video_open_services`, on unless an administrator turned it off), and the hosts that may not (`video_blocked_hosts`, a list of host names).
 */
#[Autoconfigure(public: true)]
final class VideoSettings
{
    public const OPEN_SERVICES = 'video_open_services';

    public const BLOCKED_HOSTS = 'video_blocked_hosts';

    /**
     * Keeps the site settings the two values are read from and saved to.
     */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /**
     * Whether videos on open services (PeerTube, Loops) may be posted and played. The answer is yes unless an administrator turned them off.
     */
    public function openServicesAllowed(): bool
    {
        $setting = $this->settings->get(self::OPEN_SERVICES);

        return !($setting === false || $setting === 0 || $setting === '0' || $setting === 'false');
    }

    /** @return list<string> the blocked host names, lower case */
    public function blockedHosts(): array
    {
        $blocked = $this->settings->get(self::BLOCKED_HOSTS);

        if (is_string($blocked)) {
            // a value fixed by the configuration or the environment is one string: names separated by spaces, commas or lines
            return self::cleanHosts($blocked);
        }

        return is_array($blocked) ? array_values(array_filter($blocked, static fn ($host): bool => is_string($host) && $host !== '')) : [];
    }

    /** Whether the administrator blocked a host, or the domain it is under. */
    public function isBlockedHost(string $host): bool
    {
        $host = strtolower($host);
        foreach ($this->blockedHosts() as $entry) {
            $entry = strtolower($entry);
            if ($host === $entry || str_ends_with($host, '.' . $entry)) {
                return true;
            }
        }

        return false;
    }

    /** Are the settings fixed by the site's configuration (so a page cannot change them)? */
    public function isFixed(): bool
    {
        return $this->settings->isOverridden(self::OPEN_SERVICES) || $this->settings->isOverridden(self::BLOCKED_HOSTS);
    }

    /**
     * Stores whether open services are allowed and the blocked hosts, and saves the site settings.
     *
     * @param bool         $openServices Whether videos on open services may be posted and played
     * @param list<string> $hosts        The host names to block, as blockedHosts() gives them back
     */
    public function save(bool $openServices, array $hosts): void
    {
        $this->settings->set(self::OPEN_SERVICES, $openServices);
        $this->settings->set(self::BLOCKED_HOSTS, $hosts);
        $this->settings->save();
    }

    /**
     * The host names in a piece of text an administrator typed: one to a line, or separated by spaces or commas; an address is cut down to its host.
     *
     * @return list<string> host names in lower case, each once; what is not a host name is left out
     */
    public static function cleanHosts(mixed $text): array
    {
        if (!is_string($text)) {
            return [];
        }
        $hosts = [];
        foreach (preg_split('/[\s,;]+/', strtolower($text)) ?: [] as $entry) {
            $entry = preg_replace('~\Ahttps?://~', '', $entry) ?? '';
            $entry = preg_replace('~[/?#].*\z~s', '', $entry) ?? '';
            if ($entry !== '' && preg_match(VideoUrl::HOST_PATTERN, $entry) === 1) {
                $hosts[$entry] = true;
            }
        }

        return array_map('strval', array_keys($hosts));
    }
}
