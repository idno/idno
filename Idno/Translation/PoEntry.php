<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * One entry of a gettext catalogue, as `PoFile` reads it: the source string, its plural source if it has one, the
 * translation (one for a singular entry, one for each form of a plural one) and what the file said about it.
 */
final class PoEntry
{
    /**
     * Holds one catalogue entry.
     *
     * @param string $msgid the source string
     * @param string|null $msgidPlural the plural source string, or null for a singular entry
     * @param list<string> $translations one for a singular entry, one per form for a plural one
     * @param list<string> $flags `fuzzy`, `php-format`, ...
     * @param list<string> $references `#:` lines
     * @param list<string> $extractedComments `#.` lines
     * @param list<string> $translatorComments `# ` lines
     */
    public function __construct(
        public readonly string $msgid,
        public readonly ?string $msgidPlural,
        public readonly array $translations,
        public readonly ?string $context = null,
        public readonly array $flags = [],
        public readonly array $references = [],
        public readonly array $extractedComments = [],
        public readonly array $translatorComments = [],
    )
    {
    }

    /**
     * Whether the translator's tool marked the translation as a guess that needs checking (the `fuzzy` flag).
     */
    public function isFuzzy(): bool
    {
        return in_array('fuzzy', $this->flags, true);
    }
}
