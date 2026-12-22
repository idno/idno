<?php

declare(strict_types=1);

namespace Idno\Portability;

/**
 * The document around the items of an RSS or WXR export: the template of the site's RSS type, drawn
 * with no items. The items are mixed in at the line that holds FeedExporter::MARKER.
 * (Idno\Legacy\LegacyFeedShell is the adapter over the template service.)
 */
interface FeedShell
{
    /**
     * The whole document with no items in it.
     *
     * @param string $title       the site's title
     * @param string $description the site's description
     * @param string $baseUrl     the site's address, with its trailing slash
     * @param bool   $wxr         true for the WordPress export flavour of the feed, false for plain RSS
     */
    public function render(string $title, string $description, string $baseUrl, bool $wxr): string;
}
