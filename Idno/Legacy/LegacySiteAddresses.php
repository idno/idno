<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\RedirectTarget;

/**
 * The site's own addresses from the legacy settings: the configured one, the one the visitor reached the site at, and a safe address to send a
 * visitor back to after an action.
 */
final class LegacySiteAddresses implements SiteAddresses
{
    /**
     * The site's address as it is set in the settings, with a trailing slash.
     */
    public function configuredUrl(): string
    {
        return (string) Idno::site()->config()->getURL();
    }

    /**
     * The site's address as the visitor reached it (it follows the request when the site answers at more than one address).
     */
    public function displayUrl(): string
    {
        return (string) Idno::site()->config()->getDisplayURL();
    }

    /**
     * Where to send the visitor back to: the page they came from when it is on this site, otherwise the site's own address (`RedirectTarget::sanitize()`).
     */
    public function back(PageContext $page): string
    {
        return RedirectTarget::sanitize((string) $page->request()->headers->get('Referer', ''), $this->displayUrl(), $this->configuredUrl());
    }
}
