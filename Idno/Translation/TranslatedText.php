<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * Marks the parameter of a method that is the text of a message the method translates: the method passes it to `translate()`,
 * `plural()` or `_()` itself, so the call that holds the English is the call of the helper.
 *
 *     private function say(#[TranslatedText] string $text, array $subs = []): string
 *     {
 *         return htmlentities($this->translation->translate($text, $subs), ENT_QUOTES, 'UTF-8');
 *     }
 *
 * `build-lang` reads the mark: a literal that a call of the method (in the same file) gives for that parameter is extracted like the
 * literal of a `translate()` call, so the string is in the catalogue. Without the mark such a string works at run time and is in no catalogue.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER)]
final class TranslatedText
{
}
