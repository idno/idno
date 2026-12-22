<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A language a site can be set to: its locale, its name in its own language, and whether someone who reads it has checked its translation.
 */
final class SiteLanguage
{
    /**
     * @param string $locale   the locale code, for example `sw_KE`
     * @param string $name     the language's name written in that language, for example `Kiswahili`
     * @param bool   $reviewed true when a person who reads the language has checked the translation
     */
    public function __construct(
        public readonly string $locale,
        public readonly string $name,
        public readonly bool $reviewed,
    )
    {
    }
}
