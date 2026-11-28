<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\Idno;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\RedirectTarget;

/**
 * The site's addresses, from the legacy configuration.
 */
final class LegacySiteAddresses implements SiteAddresses
{
    public function configuredUrl(): string
    {
        return (string) Idno::site()->config()->getURL();
    }

    public function displayUrl(): string
    {
        return (string) Idno::site()->config()->getDisplayURL();
    }

    public function back(PageContext $page): string
    {
        return RedirectTarget::sanitize((string) $page->request()->headers->get('Referer', ''), $this->displayUrl(), $this->configuredUrl());
    }
}
