<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What the XHR recordings of the pages that were redrawn since (the recordings are the legacy pages', and are not written again) need undone before a comparison.
 */
final class RedrawnPage
{
    /**
     * The page as the legacy page drew it, for the parts of it that were redrawn since the recording (the recording of an XHR case is not written again): the
     * quick-create cards of audio and RSVP have icons of their own, a profile has its "More" menu and a heading class for it, the Portfolios plugin's head lines and navigation item, the static pages' navigation item, the site's address on the root element and the script loaded as a module.
     */
    public static function asRecorded(string $body): string
    {
        $file = '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>';
        $body = str_replace([
            '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
            '<path d="M8 2v3"/><path d="M16 2v3"/><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18"/><path d="m9 15 2 2 4-4"/>',
            '<div class="idno-profile-heading">',
        ], [$file, $file, '<div>'], $body);

        $body = (string) preg_replace('#<div class="idno-profile-menu">.*?</details>\n</div>\n#s', '', $body);
        // the Portfolios plugin (on for a new site): its style sheet and script in the head (a signed-in member's pages have them), its item in the side navigation
        $body = (string) preg_replace('#<link rel="stylesheet" href="[^"]*/IdnoPlugins/Portfolios/css/portfolios\.css">\n<script src="[^"]*/IdnoPlugins/Portfolios/js/portfolios\.js" defer></script>\n#', '', $body);

        $body = (string) preg_replace('#<li>\n<a href="[^"]*/profile/[^"/]+/portfolios" class="idno-nav-item[^"]*"[^>]*>(?:(?!</a>).)*?<span class="idno-nav-label">Portfolios</span>\s*</a>\n</li>\n#s', '', $body);
        // the static pages' item in the side navigation (a site with a page the viewer may read has it)
        $body = (string) preg_replace('#<li>\n<a href="[^"]*/pages/" class="idno-nav-item[^"]*"[^>]*>(?:(?!</a>).)*?<span class="idno-nav-label">Pages</span>\s*</a>\n</li>\n#s', '', $body);

        // the site's address on the root element, and the look's script loaded as a module
        return str_replace(
            [' data-site-url="{site}/"', '<script type="module" src="{site}/js/idno-2026.min.js" data-confirm-ok="OK" data-confirm-cancel="Cancel"></script>'],
            ['', '<script src="{site}/js/idno-2026.min.js" defer></script>'],
            $body
        );
    }
}
