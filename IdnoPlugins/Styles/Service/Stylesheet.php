<?php

declare(strict_types=1);

namespace IdnoPlugins\Styles\Service;

use Idno\Config\SiteSettings;

/**
 * The site's own stylesheet: what the administrator typed or uploaded, the stored setting `styles` (its `css`), and the short version the pages'
 * link (`stylesheet_version()` in the head template, worked out from the stored CSS) and the stylesheet's own answer carry, so that a changed stylesheet is a new address and a copy kept from the old one is never called current.
 */
final class Stylesheet
{
    private const SETTING = 'styles';

    /**
     * @param SiteSettings $settings the site's settings, where the stored `styles` entry is kept
     */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /** The stored CSS; an empty string when there is none. */
    public function css(): string
    {
        $styles = $this->settings->get(self::SETTING);
        $css = is_array($styles) ? ($styles['css'] ?? '') : '';

        return is_string($css) ? $css : '';
    }

    /**
     * What is stored of the CSS a form sent: surrounding white space and HTML tags are removed (the text between tags stays). A stylesheet is
     * served as `text/css`, never as a page, so this is tidiness and not what keeps it from running.
     */
    public static function clean(string $css): string
    {
        return trim(strip_tags($css));
    }

    /** A name for this CSS: the same CSS always has the same version, and different CSS does not. */
    public static function versionOf(string $css): string
    {
        return substr(hash('sha256', $css), 0, 16);
    }

    /** Stores the CSS (already cleaned); a setting the boot configuration pins is left as it is. */
    public function save(string $css): void
    {
        if ($this->settings->isOverridden(self::SETTING)) {
            return;
        }
        $this->settings->set(self::SETTING, ['css' => $css]);
        $this->settings->save();
    }
}
