<?php

declare(strict_types=1);

namespace Idno\Http\Page;

/**
 * The site's addresses, as a page needs them. `Idno\Legacy\LegacySiteAddresses` answers over the site's configuration.
 */
interface SiteAddresses
{
    /**
     * The address the site is configured with (its scheme is the configured one).
     */
    public function configuredUrl(): string;

    /**
     * The site's address as it is shown: where the scheme follows the request. It ends with a slash.
     */
    public function displayUrl(): string;

    /**
     * Where to send the browser back to: the request's `Referer` when it is a page of this site, else the site's address (`RedirectTarget::sanitize()`).
     */
    public function back(PageContext $page): string;
}
