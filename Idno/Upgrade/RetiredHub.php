<?php

declare(strict_types=1);

namespace Idno\Upgrade;

/**
 * The WebSub hub 1.x filled in for every site. A site's stored settings hold it whenever the settings were saved, though nobody chose it, and a site
 * that keeps it goes on telling that service about every post. The upgrade leaves it out; a hub the owner chose is kept as it is.
 */
final class RetiredHub
{
    public const ADDRESS = 'https://withknown.superfeedr.com/';

    /**
     * The settings document without the hub 1.x filled in.
     *
     * @param array<int|string, mixed> $settings The settings document of a site.
     *
     * @return array<int|string, mixed> The same document, with `hub` emptied when it holds the address the 1.x installation filled in.
     */
    public static function without(array $settings): array
    {
        $hub = $settings['hub'] ?? null;
        if (is_string($hub) && rtrim(strtolower(trim($hub)), '/') === rtrim(self::ADDRESS, '/')) {
            $settings['hub'] = '';
        }

        return $settings;
    }
}
