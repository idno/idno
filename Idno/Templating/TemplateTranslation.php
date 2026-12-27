<?php

declare(strict_types=1);

namespace Idno\Templating;

/**
 * The site's translation, for the `t()` and `t_plural()` functions of a Twig template (Idno\Legacy\LegacyTemplateTranslation is over
 * Idno\Core\Language).
 */
interface TemplateTranslation
{
    /**
     * The text in the page's language, or the text itself when the language has no translation of it.
     *
     * @param array<int, mixed> $subs values for the `%s` placeholders of the translation, as sprintf takes them
     */
    public function translate(string $text, array $subs = []): string;

    /**
     * The form of a counted phrase for the count in the page's language, filled in with `$subs` (the count alone when
     * it is empty): `plural('%d star', '%d stars', 3)`.
     *
     * @param array<int, mixed> $subs values for the specifiers of the chosen form, as sprintf takes them; the count alone when empty
     */
    public function plural(string $singular, string $plural, int $count, array $subs = []): string;

    /**
     * The locale whose core catalogue serves the page, `en_US` when none does.
     */
    public function locale(): string;
}
