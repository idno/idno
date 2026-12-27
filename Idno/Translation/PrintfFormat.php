<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * The placeholders of a string that goes through `sprintf()`, read with PHP's grammar: `%[argnum$][flags][width][.precision]conversion`,
 * `%%` for a percent sign. Pure: the extraction (which marks such a string `php-format`) and the catalogue checks read placeholders the same way.
 */
final class PrintfFormat
{
    private const SPECIFIER = '/\G%(?:(\d+)\$)?(?:[-+ 0]|\'.)*\d*(?:\.\d+)?([bcdeEfFgGhHosuxX])/s';

    /**
     * Reads the placeholders, the `%%` and the stray `%` signs of a string.
     *
     * @return array{specs: list<array{arg: ?int, conversion: string, text: string}>, percents: int, strays: list<string>}
     *     the placeholders in order (`arg` is the number of a numbered one), the number of `%%`, and each `%` that starts neither (shown with what follows it)
     */
    public static function parse(string $text): array
    {
        $specs = [];
        $strays = [];
        $percents = 0;
        $length = strlen($text);
        $offset = 0;
        while (($at = strpos($text, '%', $offset)) !== false) {
            if (($text[$at + 1] ?? '') === '%') {
                ++$percents;
                $offset = $at + 2;
                continue;
            }
            if (preg_match(self::SPECIFIER, $text, $match, 0, $at) === 1) {
                $specs[] = ['arg' => ($match[1] ?? '') !== '' ? (int) $match[1] : null, 'conversion' => $match[2], 'text' => $match[0]];
                $offset = $at + strlen($match[0]);
                continue;
            }
            $strays[] = substr($text, $at, min(3, $length - $at));
            $offset = $at + 1;
        }

        return ['specs' => $specs, 'percents' => $percents, 'strays' => $strays];
    }

    /** Whether the text holds a placeholder (a `%%` alone is not one). */
    public static function hasPlaceholder(string $text): bool
    {
        return self::parse($text)['specs'] !== [];
    }
}
