<?php

declare(strict_types=1);

namespace IdnoPlugins\Styles\Service;

use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `stylesheet_version()` for the Styles plugin's head template: the version of the stored CSS, worked out from the CSS itself each time the link is
 * drawn, so it can never disagree with what the stylesheet's address serves. Empty when there is no CSS.
 */
final class StylesheetTwigExtension extends AbstractExtension
{
    /** Takes the stylesheet service the stored CSS is read from. */
    public function __construct(private readonly Stylesheet $stylesheet)
    {
    }

    /**
     * The template function `stylesheet_version()`, which gives the version string the stylesheet's link carries, so a change to the CSS is fetched at once.
     */
    public function getFunctions(): array
    {
        return [new TwigFunction('stylesheet_version', $this->version(...))];
    }

    /** Returns the version of the stored CSS, or an empty string when there is none. */
    private function version(): string
    {
        $css = $this->stylesheet->css();

        return $css === '' ? '' : Stylesheet::versionOf($css);
    }
}
