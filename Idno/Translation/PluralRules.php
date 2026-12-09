<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * Which form of a counted phrase a language uses for a count. A fixed table, never the `Plural-Forms` expression
 * of a catalogue (that would be code read from a file): one form for Japanese, Korean, Chinese and Malay, "0 and 1 are
 * singular" for French, and the English rule (one is singular) for every other language, the ones not in the table included.
 * Pure: nothing here knows the site.
 */
final class PluralRules
{
    /** @var list<string> languages with one form */
    private const ONE_FORM = ['ja', 'ko', 'zh', 'ms'];

    /** @var list<string> languages for which 0 and 1 both take the first form */
    private const FIRST_FORM_FOR_ZERO_AND_ONE = ['fr'];

    /**
     * The index of the form a language uses for a count; the size of the count decides, so -1 reads like 1.
     */
    public static function index(string $locale, int $count): int
    {
        $count = $count === PHP_INT_MIN ? PHP_INT_MAX : abs($count);
        $language = self::language($locale);
        if (in_array($language, self::ONE_FORM, true)) {
            return 0;
        }
        if (in_array($language, self::FIRST_FORM_FOR_ZERO_AND_ONE, true)) {
            return $count > 1 ? 1 : 0;
        }

        return $count !== 1 ? 1 : 0;
    }

    /**
     * How many forms the language has (the `nplurals` of its catalogues).
     */
    public static function count(string $locale): int
    {
        return in_array(self::language($locale), self::ONE_FORM, true) ? 1 : 2;
    }

    /**
     * Whether the language has one form only and `$index` is it.
     */
    public static function servesOnlyOne(string $locale, int $index): bool
    {
        return self::count($locale) === 1 && $index === 0;
    }

    /**
     * Whether the form at `$index` is the one for the count 1 and for no other count (the English "one star"): a translation of such a form
     * may leave the count out ("one star"). A form that also serves 0 or the larger counts (French form 0, the only form of Japanese) must carry the number.
     * Not the same as `servesOnlyOne()`, which is about languages that have a single form.
     */
    public static function formIsOnlyForTheCountOne(string $locale, int $index): bool
    {
        if (self::index($locale, 1) !== $index) {
            return false;
        }
        foreach ([0, 2, 3, 5, 11, 21, 100] as $count) {
            if (self::index($locale, $count) === $index) {
                return false;
            }
        }

        return true;
    }

    /**
     * The `Plural-Forms` header a catalogue of the language carries.
     */
    public static function header(string $locale): string
    {
        $language = self::language($locale);
        if (in_array($language, self::ONE_FORM, true)) {
            return 'nplurals=1; plural=0;';
        }

        return in_array($language, self::FIRST_FORM_FOR_ZERO_AND_ONE, true) ? 'nplurals=2; plural=(n > 1);' : 'nplurals=2; plural=(n != 1);';
    }

    /** The language of a locale (`fr` of `fr_CA` or `fr-CA`), lower case; '' for a value that is not a locale. */
    private static function language(string $locale): string
    {
        return preg_match('/^([A-Za-z]{2,3})(?:[_-]|\z)/', $locale, $match) === 1 ? strtolower($match[1]) : '';
    }
}
