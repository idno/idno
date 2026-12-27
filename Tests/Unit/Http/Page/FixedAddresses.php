<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Page;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\RedirectTarget;

/**
 * A site at `https://example.com/`, for a test.
 */
final class FixedAddresses implements SiteAddresses
{
    /**
     * The address of the site as configured.
     */
    public function configuredUrl(): string
    {
        return 'https://example.com/';
    }

    /**
     * The address of the site as shown.
     */
    public function displayUrl(): string
    {
        return 'https://example.com/';
    }

    /**
     * The page the visitor came from, if it is on this site, otherwise the site's address.
     *
     * @param PageContext $page The request being answered
     */
    public function back(PageContext $page): string
    {
        return RedirectTarget::sanitize((string) $page->request()->headers->get('Referer', ''), $this->displayUrl(), $this->configuredUrl());
    }
}
