<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\BootConfig;
use Idno\Core\Idno;
use Idno\Identity\SiteAddresses;

/**
 * The addresses that are the site's, for deciding which records an address names (`Idno\Identity\SiteAddresses`): the address the legacy application is served at
 * now (read each time, since a test or a command can change it) and the boot setting `previous_addresses`. Without the legacy application there is no current
 * address, and the site has only its previous ones.
 *
 * (`LegacySiteAddresses` is another thing: the configured and display addresses a page redirects with.)
 */
final class LegacyIdentityAddresses
{
    private ?string $url = null;

    private ?SiteAddresses $addresses = null;

    /**
     * @param BootConfig $config The boot configuration, where `previous_addresses` is read from
     */
    public function __construct(private readonly BootConfig $config)
    {
    }

    /**
     * The site's addresses now. The result is kept until the address the legacy application is served at changes.
     */
    public function current(): SiteAddresses
    {
        $site = Idno::site();
        $url = $site instanceof Idno ? (string) $site->config()->getURL() : '';
        if ($this->addresses === null || $this->url !== $url) {
            $this->addresses = SiteAddresses::fromBootConfig($this->config->all(), $url);
            $this->url = $url;
        }

        return $this->addresses;
    }
}
