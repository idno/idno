<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A language a site can be set to: its locale, its name in its own language, and whether someone who reads it has checked its translation.
 */
final class SiteLanguage
{
    public function __construct(
        public readonly string $locale,
        public readonly string $name,
        public readonly bool $reviewed,
    )
    {
    }
}
