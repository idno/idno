<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\DefaultTemplate;
use Idno\Portability\FeedShell;

/**
 * Draws the feed export's document shell: the outer RSS (or WordPress export) document, using the site's RSS template with no items in it, so the
 * export can write the items itself one at a time.
 */
final class LegacyFeedShell implements FeedShell
{
    /**
     * Draws the export's outer document, with no items in it.
     *
     * @param string $title the feed's title
     * @param string $description the feed's description
     * @param string $baseUrl the site's address
     * @param bool $wxr whether to draw the WordPress export document and not plain RSS
     */
    public function render(string $title, string $description, string $baseUrl, bool $wxr): string
    {
        $theme = new DefaultTemplate();
        $theme->setTemplateType('rss');

        return (string) $theme->__(
            [
                'title' => $title,
                'description' => $description,
                'body' => $theme->__(
                    [
                        'items' => [],
                        'offset' => 0,
                        'count' => 0,
                        'subject' => [],
                        'base_url' => $baseUrl,
                        'wxr_mode' => $wxr,
                    ]
                )->draw('pages/home'),
                'wxr_mode' => $wxr,
                'export_marker' => true,
            ]
        )->drawPage(false);
    }
}
