<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Controller\Discovery\SiteIcons;

/**
 * The site's icons, title and address for the web app manifest and the icon links, read from the legacy application when asked.
 */
final class LegacySiteIcons implements SiteIcons
{
    /**
     * The site's icons, as the legacy application lists them.
     */
    public function icons(): array
    {
        return Idno::site()->getSiteIcons();
    }

    /**
     * The site's title.
     */
    public function title(): string
    {
        return (string) Idno::site()->config()->getTitle();
    }

    /**
     * The site's address as the visitor reached it.
     */
    public function displayUrl(): string
    {
        return (string) Idno::site()->config()->getDisplayURL();
    }
}
