<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Config\BootConfig;
use Idno\Identity\SiteAddresses;
use Idno\Storage\SettingsRecordStore;

/**
 * The addresses the site has been served at, for the upgrade and the MongoDB import, which run without the legacy application and so cannot ask the site's
 * configuration: the current address (`url` of the boot configuration, else the stored `url` setting) and every address it had before (the boot setting
 * `previous_addresses`, and the stored `url` when the boot configuration names another). Nothing is guessed: a site with no address of its own has none.
 *
 * A plain helper of the upgrade, built by the container.
 */
final class KnownAddresses
{
    /**
     * Takes the boot configuration, which may name the site's address.
     */
    public function __construct(private readonly BootConfig $boot)
    {
    }

    /**
     * The site's addresses, the stored `url` setting read from a database that holds the settings, or null when none is known.
     */
    public function forDatabase(Connection $db): ?SiteAddresses
    {
        $value = $db->fetchOne('select `value` from `' . SettingsRecordStore::TABLE . '` where `name` = ?', ['url']);

        return $this->forStored(is_string($value) ? json_decode($value, true) : null);
    }

    /**
     * The site's addresses, given the stored `url` setting (or null when the site has none).
     */
    public function forStored(mixed $storedUrl): ?SiteAddresses
    {
        $boot = $this->boot->get('url');
        $stored = is_string($storedUrl) ? trim($storedUrl) : '';
        $current = is_string($boot) && trim($boot) !== '' ? trim($boot) : $stored;
        if (preg_match('#^https?://[^/\s]+#i', $current) !== 1) {
            return null;
        }
        $previous = SiteAddresses::previousFromConfig($this->boot->all());
        if ($stored !== '' && preg_match('#^https?://[^/\s]+#i', $stored) === 1 && rtrim($stored, '/') !== rtrim($current, '/')) {
            $previous[] = rtrim($stored, '/') . '/';
        }

        return new SiteAddresses($current, array_values(array_unique($previous)));
    }
}
